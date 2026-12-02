<?php

namespace Tests\Feature;

use App\Modules\Products\Models\Product;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\EventPublisher;
use App\Shared\Contracts\WarehouseGateway;
use App\Shared\Logging\ObservabilityJsonFormatter;
use App\Shared\Observability\CorrelationContext;
use App\Shared\Observability\MetricsCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Tests\Support\FakeEventPublisher;
use Tests\Support\FakeWarehouse;
use Tests\Support\ResetsAuthPerRequest;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ObservabilityTest extends TestCase
{
    use RefreshDatabase;
    use ResetsAuthPerRequest;

    private FakeWarehouse $warehouse;
    private FakeEventPublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();
        MetricsCollector::resetMemory();
        config([
            'jwt.secret' => str_repeat('k', 64),
            'broadcasting.default' => 'null',
            'observability.metrics_driver' => 'memory',
            'observability.instance_name' => 'app-test',
        ]);
        $this->warehouse = new FakeWarehouse();
        $this->publisher = new FakeEventPublisher();
        $this->app->instance(WarehouseGateway::class, $this->warehouse);
        $this->app->instance(EventPublisher::class, $this->publisher);
    }

    public function test_correlation_id_is_generated_and_returned_in_header(): void
    {
        $res = $this->getJson('/api/v1/products')->assertOk();
        $cid = $res->headers->get('X-Correlation-ID');

        $this->assertNotEmpty($cid);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]{8,64}$/', $cid);
    }

    public function test_incoming_correlation_id_is_preserved_and_propagated_to_order_event(): void
    {
        $customer = new User(['name' => 'Sara', 'email' => 'sara@example.com', 'password' => 'Password123']);
        $customer->role = User::ROLE_CUSTOMER;
        $customer->save();

        $product = Product::create(['name' => 'Mouse', 'price' => '20.00', 'category' => 'electronics']);
        $this->warehouse->stock[$product->id] = 10;

        $cid = 'trace-e2e-12345';
        $res = $this->withHeaders([
            'Authorization' => 'Bearer '.JWTAuth::fromUser($customer),
            'X-Correlation-ID' => $cid,
        ])->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame($cid, $res->headers->get('X-Correlation-ID'));
        $this->assertCount(1, $this->publisher->published);
        $this->assertSame($cid, $this->publisher->published[0]['payload']['correlation_id']);
    }

    public function test_metrics_endpoint_exposes_requests_duration_and_errors_per_instance(): void
    {
        $this->getJson('/api/v1/products')->assertOk();
        $this->getJson('/api/v1/products/999999')->assertNotFound();

        $metrics = $this->get('/metrics')->assertOk();
        $this->assertStringStartsWith('text/plain', (string) $metrics->headers->get('Content-Type'));

        $body = $metrics->getContent();
        $this->assertStringContainsString('http_requests_total{app_instance="app-test",method="GET",route="/api/v1/products",status="200"} 1', $body);
        $this->assertStringContainsString('http_request_duration_seconds_bucket{app_instance="app-test",method="GET",route="/api/v1/products",le="+Inf"} 1', $body);
        $this->assertStringContainsString('http_errors_total{app_instance="app-test",error_code="NOT_FOUND",method="GET",route="/api/v1/products/{product}",status="404",status_class="4xx"} 1', $body);
    }

    public function test_json_log_formatter_includes_correlation_id_and_redacts_secrets(): void
    {
        $stream = fopen('php://memory', 'r+');
        $handler = new StreamHandler($stream);
        $handler->setFormatter(new ObservabilityJsonFormatter());
        $logger = new Logger('test', [$handler]);

        $this->app->make(CorrelationContext::class)->set('cid-secret-check');

        $fakeJwt = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.signature123456';
        $logger->info("Login Bearer {$fakeJwt} db=postgresql://shop:SuperSecretPass@db:5432/shop", [
            'password' => 'MyPlainPassword!123',
            'nested' => [
                'access_token' => $fakeJwt,
                'authorization' => "Bearer {$fakeJwt}",
            ],
            'safe_field' => 'ok',
        ]);

        rewind($stream);
        $line = stream_get_contents($stream);
        fclose($stream);

        $decoded = json_decode(trim((string) $line), true);
        $this->assertIsArray($decoded);
        $this->assertSame('cid-secret-check', $decoded['correlation_id']);
        $this->assertSame('app-test', $decoded['instance']);
        $this->assertSame('[REDACTED]', $decoded['context']['password']);
        $this->assertSame('[REDACTED]', $decoded['context']['nested']['access_token']);
        $this->assertSame('[REDACTED]', $decoded['context']['nested']['authorization']);
        $this->assertSame('ok', $decoded['context']['safe_field']);
        $this->assertStringNotContainsString('MyPlainPassword!123', (string) $line);
        $this->assertStringNotContainsString('SuperSecretPass', (string) $line);
        $this->assertStringNotContainsString($fakeJwt, (string) $line);
    }
}
