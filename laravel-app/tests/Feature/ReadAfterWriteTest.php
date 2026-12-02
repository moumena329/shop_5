<?php

namespace Tests\Feature;

use App\Modules\Products\Models\Product;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\WarehouseGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeWarehouse;
use Tests\Support\ResetsAuthPerRequest;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ReadAfterWriteTest extends TestCase
{
    use RefreshDatabase;
    use ResetsAuthPerRequest;

    private FakeWarehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jwt.secret' => str_repeat('k', 64),
            'database.connections.pgsql.write.host' => ['primary-host'],
            'database.connections.pgsql.read.host' => ['replica-host'],
            'perf.read_after_write_seconds' => 5,
            'perf.debug_headers' => true,
        ]);
        Cache::flush();
        $this->warehouse = new FakeWarehouse();
        $this->app->instance(WarehouseGateway::class, $this->warehouse);
    }

    private function customer(string $email = 'c@x.com'): User
    {
        $u = new User(['name' => $email, 'email' => $email, 'password' => 'Password123']);
        $u->role = 'customer';
        $u->save();

        return $u;
    }

    private function bearer(User $u): array
    {
        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($u)];
    }

    private function orderBody(Product $p): array
    {
        return ['items' => [['product_id' => $p->id, 'quantity' => 1]]];
    }

    public function test_reads_go_to_the_replica_when_the_user_has_not_written(): void
    {
        $this->getJson('/api/v1/products')->assertHeader('X-Read-From', 'replica');

        $u = $this->customer();
        $this->getJson('/api/v1/orders', $this->bearer($u))->assertHeader('X-Read-From', 'replica');
    }

    public function test_after_a_write_the_user_reads_from_the_primary_until_the_window_ends(): void
    {
        $u = $this->customer();
        $p = Product::create(['name' => 'P', 'price' => '3.00', 'category' => 'c']);
        $this->warehouse->stock[$p->id] = 10;
        $h = $this->bearer($u);

        $this->postJson('/api/v1/orders', $this->orderBody($p), $h)->assertCreated();

        $this->getJson('/api/v1/orders', $h)->assertHeader('X-Read-From', 'primary')->assertJsonCount(1, 'data');

        Cache::forget("rw:pin:{$u->id}");

        $this->getJson('/api/v1/orders', $h)->assertHeader('X-Read-From', 'replica');
    }

    public function test_pinning_is_per_user_so_other_users_keep_using_the_replica(): void
    {
        $a = $this->customer('a@x.com');
        $b = $this->customer('b@x.com');
        $p = Product::create(['name' => 'P', 'price' => '3.00', 'category' => 'c']);
        $this->warehouse->stock[$p->id] = 10;

        $this->postJson('/api/v1/orders', $this->orderBody($p), $this->bearer($a))->assertCreated();

        $this->getJson('/api/v1/orders', $this->bearer($a))->assertHeader('X-Read-From', 'primary');
        $this->getJson('/api/v1/orders', $this->bearer($b))->assertHeader('X-Read-From', 'replica');
    }

    public function test_a_freshly_registered_user_is_pinned_so_the_new_account_is_found(): void
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'New', 'email' => 'new@x.com', 'password' => 'Password123',
        ])->assertCreated();

        $token = $res->json('data.access_token');

        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])
            ->assertOk()->assertHeader('X-Read-From', 'primary')->assertJsonPath('data.email', 'new@x.com');
    }

    public function test_pinning_can_be_turned_off(): void
    {
        config(['perf.read_after_write_seconds' => 0]);
        $u = $this->customer();
        $p = Product::create(['name' => 'P', 'price' => '3.00', 'category' => 'c']);
        $this->warehouse->stock[$p->id] = 10;
        $h = $this->bearer($u);

        $this->postJson('/api/v1/orders', $this->orderBody($p), $h)->assertCreated();
        $this->getJson('/api/v1/orders', $h)->assertHeader('X-Read-From', 'replica');
    }

    public function test_without_a_replica_everything_reads_from_the_primary(): void
    {
        config(['database.connections.pgsql.read.host' => ['primary-host']]);

        $this->getJson('/api/v1/products')->assertHeader('X-Read-From', 'primary');
    }
}
