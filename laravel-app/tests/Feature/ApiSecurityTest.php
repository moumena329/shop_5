<?php

namespace Tests\Feature;

use App\Modules\Products\Models\Product;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\WarehouseGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeWarehouse;
use Tests\Support\ResetsAuthPerRequest;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ApiSecurityTest extends TestCase
{
    use RefreshDatabase;
    use ResetsAuthPerRequest;

    private FakeWarehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('k', 64)]);
        $this->warehouse = new FakeWarehouse();
        $this->app->instance(WarehouseGateway::class, $this->warehouse);
    }

    private function user(string $role, string $email): User
    {
        $u = new User(['name' => $email, 'email' => $email, 'password' => 'Password123']);
        $u->role = $role;
        $u->save();
        return $u;
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();
        return $this->withHeader('Authorization', 'Bearer '.JWTAuth::fromUser($u));
    }

    private function product(int $stock): Product
    {
        $p = Product::create(['name' => 'P', 'price' => '10.00', 'category' => 'c']);
        $this->warehouse->stock[$p->id] = $stock;
        return $p;
    }

    public function test_unauthenticated_request_is_rejected_with_unified_error(): void
    {
        $this->getJson('/api/v1/orders')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_customer_cannot_open_another_customers_order(): void
    {
        $a = $this->user('customer', 'a@x.com');
        $b = $this->user('customer', 'b@x.com');
        $p = $this->product(5);

        $id = $this->as($a)->postJson('/api/v1/orders', ['items' => [['product_id' => $p->id, 'quantity' => 1]]])
            ->assertCreated()->json('data.id');

        $this->as($b)->getJson("/api/v1/orders/{$id}")->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $this->as($a)->getJson("/api/v1/orders/{$id}")->assertOk();
    }

    public function test_customer_cannot_change_order_status_but_admin_can(): void
    {
        $c = $this->user('customer', 'c@x.com');
        $admin = $this->user('admin', 'admin@x.com');
        $p = $this->product(5);
        $id = $this->as($c)->postJson('/api/v1/orders', ['items' => [['product_id' => $p->id, 'quantity' => 1]]])->json('data.id');

        $this->as($c)->patchJson("/api/v1/orders/{$id}/status", ['status' => 'confirmed'])->assertForbidden();
        $this->as($admin)->patchJson("/api/v1/orders/{$id}/status", ['status' => 'confirmed'])
            ->assertOk()->assertJsonPath('data.status', 'confirmed');
    }

    public function test_insufficient_stock_rejects_order_and_nothing_is_saved(): void
    {
        $c = $this->user('customer', 'c@x.com');
        $p = $this->product(1);

        $this->as($c)->postJson('/api/v1/orders', ['items' => [['product_id' => $p->id, 'quantity' => 2]]])
            ->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(1, $this->warehouse->stock[$p->id]);
    }

    public function test_warehouse_down_returns_clear_503_and_product_page_degrades(): void
    {
        $c = $this->user('customer', 'c@x.com');
        $p = $this->product(3);
        $this->warehouse->down = true;

        $this->as($c)->postJson('/api/v1/orders', ['items' => [['product_id' => $p->id, 'quantity' => 1]]])
            ->assertStatus(503)->assertJsonPath('error.code', 'WAREHOUSE_UNAVAILABLE');
        $this->getJson("/api/v1/products/{$p->id}")->assertOk()->assertJsonPath('data.stock.status', 'unavailable');
    }

    public function test_cancelling_an_order_returns_stock(): void
    {
        $c = $this->user('customer', 'c@x.com');
        $admin = $this->user('admin', 'admin@x.com');
        $p = $this->product(2);
        $id = $this->as($c)->postJson('/api/v1/orders', ['items' => [['product_id' => $p->id, 'quantity' => 2]]])->json('data.id');
        $this->assertSame(0, $this->warehouse->stock[$p->id]);

        $this->as($admin)->patchJson("/api/v1/orders/{$id}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertSame(2, $this->warehouse->stock[$p->id]);
    }
}
