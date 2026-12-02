<?php

namespace Tests\Feature;

use App\Modules\Products\Models\Product;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\WarehouseGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeWarehouse;
use Tests\Support\ResetsAuthPerRequest;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class PerformanceCacheTest extends TestCase
{
    use RefreshDatabase;
    use ResetsAuthPerRequest;

    private FakeWarehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('k', 64)]);
        Cache::flush();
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

    private function token(User $u): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($u)];
    }

    public function test_product_edit_is_visible_immediately_even_though_it_is_cached(): void
    {
        $admin = $this->user('admin', 'admin@x.com');
        $p = Product::create(['name' => 'Old name', 'price' => '10.00', 'category' => 'c']);
        $url = "/api/v1/products/{$p->id}";

        $this->getJson($url)->assertOk()->assertHeader('X-Cache', 'MISS')->assertJsonPath('data.name', 'Old name');
        $this->getJson($url)->assertOk()->assertHeader('X-Cache', 'HIT')->assertJsonPath('data.name', 'Old name');

        $this->patchJson($url, ['name' => 'New name', 'price' => '12.50'], $this->token($admin))->assertOk();

        $this->getJson($url)->assertOk()->assertHeader('X-Cache', 'MISS')
            ->assertJsonPath('data.name', 'New name')->assertJsonPath('data.price', '12.50');
    }

    public function test_product_list_cache_is_invalidated_when_a_product_changes(): void
    {
        $admin = $this->user('admin', 'admin@x.com');
        $p = Product::create(['name' => 'Lamp', 'price' => '5.00', 'category' => 'home']);

        $this->getJson('/api/v1/products?category=home')->assertHeader('X-Cache', 'MISS');
        $this->getJson('/api/v1/products?category=home')->assertHeader('X-Cache', 'HIT');

        $this->patchJson("/api/v1/products/{$p->id}", ['name' => 'Big Lamp'], $this->token($admin))->assertOk();

        $this->getJson('/api/v1/products?category=home')->assertHeader('X-Cache', 'MISS')
            ->assertJsonPath('data.0.name', 'Big Lamp');
    }

    public function test_etag_returns_304_when_unchanged_and_200_after_an_edit(): void
    {
        $admin = $this->user('admin', 'admin@x.com');
        $p = Product::create(['name' => 'Mouse', 'price' => '9.00', 'category' => 'c']);
        $url = "/api/v1/products/{$p->id}";

        $first = $this->getJson($url)->assertOk();
        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->getJson($url, ['If-None-Match' => $etag])->assertStatus(304);

        $this->patchJson($url, ['name' => 'Mouse Pro'], $this->token($admin))->assertOk();

        $after = $this->getJson($url, ['If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $after->headers->get('ETag'));
        $after->assertJsonPath('data.name', 'Mouse Pro');
    }

    public function test_only_admin_can_edit_a_product(): void
    {
        $customer = $this->user('customer', 'c@x.com');
        $p = Product::create(['name' => 'X', 'price' => '1.00', 'category' => 'c']);

        $this->patchJson("/api/v1/products/{$p->id}", ['name' => 'Hacked'], $this->token($customer))->assertForbidden();
        $this->patchJson("/api/v1/products/{$p->id}", ['name' => 'Hacked'])->assertUnauthorized();
    }

    public function test_orders_list_runs_a_constant_number_of_queries_no_n_plus_one(): void
    {
        $customer = $this->user('customer', 'c@x.com');
        $p = Product::create(['name' => 'P', 'price' => '2.00', 'category' => 'c']);
        $this->warehouse->stock[$p->id] = 1000;
        $headers = $this->token($customer);

        $create = fn (int $n) => collect(range(1, $n))->each(
            fn () => $this->postJson('/api/v1/orders', ['items' => [['product_id' => $p->id, 'quantity' => 1]]], $headers)->assertCreated()
        );
        $count = function () use ($headers): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/orders?per_page=15', $headers)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $create(3);
        $few = $count();
        $create(9);
        $many = $count();

        $this->assertSame($few, $many, 'query count must not grow with the number of orders (N+1)');
    }

    public function test_stock_is_never_cached_only_product_data_is(): void
    {
        $p = Product::create(['name' => 'Lamp', 'price' => '5.00', 'category' => 'home']);
        $this->warehouse->stock[$p->id] = 5;
        $url = "/api/v1/products/{$p->id}";

        $this->getJson($url)->assertOk()->assertHeader('X-Cache', 'MISS')->assertJsonPath('data.stock.available', 5);

        $this->warehouse->stock[$p->id] = 3;

        $this->getJson($url)->assertOk()->assertHeader('X-Cache', 'HIT')->assertJsonPath('data.stock.available', 3);
    }

    public function test_cache_can_be_disabled_for_the_baseline_and_edits_still_show(): void
    {
        config(['perf.cache_enabled' => false]);
        $admin = $this->user('admin', 'admin@x.com');
        $p = Product::create(['name' => 'Before', 'price' => '2.00', 'category' => 'c']);
        $url = "/api/v1/products/{$p->id}";

        $this->getJson($url)->assertHeader('X-Cache', 'MISS');
        $this->getJson($url)->assertHeader('X-Cache', 'MISS');

        $this->patchJson($url, ['name' => 'After'], $this->token($admin))->assertOk();
        $this->getJson($url)->assertJsonPath('data.name', 'After');
    }

    public function test_product_list_supports_etag_and_304(): void
    {
        Product::create(['name' => 'A', 'price' => '1.00', 'category' => 'c']);

        $etag = $this->getJson('/api/v1/products')->assertOk()->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->getJson('/api/v1/products', ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function test_public_product_pages_revalidate_but_private_data_is_never_cacheable(): void
    {
        $customer = $this->user('customer', 'c@x.com');
        $p = Product::create(['name' => 'A', 'price' => '1.00', 'category' => 'c']);

        $public = $this->getJson("/api/v1/products/{$p->id}")->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $public);
        $this->assertStringContainsString('max-age=0', $public);

        $private = $this->getJson('/api/v1/orders', $this->token($customer))->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $private);
        $this->assertStringNotContainsString('public', $private);
    }

    public function test_disabling_eager_loading_reproduces_n_plus_one(): void
    {
        config(['perf.eager_loading' => false]);
        $customer = $this->user('customer', 'c@x.com');
        $p = Product::create(['name' => 'P', 'price' => '2.00', 'category' => 'c']);
        $this->warehouse->stock[$p->id] = 1000;
        $headers = $this->token($customer);

        $create = fn (int $n) => collect(range(1, $n))->each(
            fn () => $this->postJson('/api/v1/orders', ['items' => [['product_id' => $p->id, 'quantity' => 1]]], $headers)->assertCreated()
        );
        $count = function () use ($headers): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/orders?per_page=15', $headers)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $create(3);
        $few = $count();
        $create(9);
        $many = $count();

        $this->assertGreaterThan($few, $many, 'without eager loading, queries must grow with the number of orders');
        $this->assertSame(9, $many - $few, 'exactly one extra items query per extra order (1 + N)');
    }

    public function test_perf_indexes_command_rejects_an_unknown_action(): void
    {
        $this->artisan('perf:indexes', ['action' => 'bogus'])->assertExitCode(2);
    }
}
