<?php

namespace Tests\Feature;

use App\Modules\Products\Models\Product;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\EventPublisher;
use App\Shared\Contracts\WarehouseGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeEventPublisher;
use Tests\Support\FakeWarehouse;
use Tests\Support\ResetsAuthPerRequest;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class AsyncOrderQueueTest extends TestCase
{
    use RefreshDatabase;
    use ResetsAuthPerRequest;

    private FakeWarehouse $warehouse;
    private FakeEventPublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jwt.secret' => str_repeat('k', 64),
            'broadcasting.default' => 'null',
        ]);
        $this->warehouse = new FakeWarehouse();
        $this->publisher = new FakeEventPublisher();
        $this->app->instance(WarehouseGateway::class, $this->warehouse);
        $this->app->instance(EventPublisher::class, $this->publisher);
    }

    private function user(string $role, string $email, string $name = 'Customer'): User
    {
        $u = new User(['name' => $name, 'email' => $email, 'password' => 'Password123']);
        $u->role = $role;
        $u->save();

        return $u;
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.JWTAuth::fromUser($u));
    }

    private function product(int $stock, string $price = '25.50'): Product
    {
        $p = Product::create(['name' => 'Mechanical Keyboard', 'price' => $price, 'category' => 'electronics']);
        $this->warehouse->stock[$p->id] = $stock;

        return $p;
    }

    public function test_creating_order_publishes_order_placed_event_to_rabbitmq_with_full_payload(): void
    {
        $customer = $this->user('customer', 'sara@example.com', 'Sara');
        $product = $this->product(10, '30.00');

        $res = $this->as($customer)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated();

        $orderId = $res->json('data.id');

        $this->assertCount(1, $this->publisher->published);
        $msg = $this->publisher->published[0];
        $this->assertSame('order.placed', $msg['routing_key']);
        $this->assertNotEmpty($msg['payload']['event_id']);
        $this->assertSame('order.placed', $msg['payload']['event_type']);
        $this->assertSame($orderId, $msg['payload']['order_id']);
        $this->assertSame('60.00', $msg['payload']['total']);
        $this->assertSame('sara@example.com', $msg['payload']['customer']['email']);
        $this->assertSame('Sara', $msg['payload']['customer']['name']);
        $this->assertCount(1, $msg['payload']['items']);
        $this->assertSame('Mechanical Keyboard', $msg['payload']['items'][0]['product_name']);
        $this->assertSame(2, $msg['payload']['items'][0]['quantity']);
    }

    public function test_rabbitmq_outage_does_not_fail_order_creation_or_rollback_stock(): void
    {
        $customer = $this->user('customer', 'ali@example.com', 'Ali');
        $product = $this->product(5, '15.00');
        $this->publisher->down = true;

        $this->as($customer)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated();

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertSame(3, $this->warehouse->stock[$product->id]);
    }
}
