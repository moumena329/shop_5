<?php

namespace Tests\Feature;

use App\Modules\Notifications\Broadcasts\OrderCreatedBroadcast;
use App\Modules\Notifications\Broadcasts\OrderStatusChangedBroadcast;
use App\Modules\Products\Models\Product;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\EventPublisher;
use App\Shared\Contracts\WarehouseGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakeEventPublisher;
use Tests\Support\FakeWarehouse;
use Tests\Support\ResetsAuthPerRequest;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class RealtimeBroadcastTest extends TestCase
{
    use RefreshDatabase;
    use ResetsAuthPerRequest;

    private FakeWarehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jwt.secret' => str_repeat('k', 64),
            'broadcasting.default' => 'null',
            'broadcasting.connections.reverb.key' => 'test-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-reverb-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        $this->warehouse = new FakeWarehouse();
        $this->app->instance(WarehouseGateway::class, $this->warehouse);
        $this->app->instance(EventPublisher::class, new FakeEventPublisher());
    }

    private function user(string $role, string $email, string $name = 'User'): User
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

    private function product(int $stock = 5): Product
    {
        $p = Product::create(['name' => 'Headset', 'price' => '40.00', 'category' => 'electronics']);
        $this->warehouse->stock[$p->id] = $stock;

        return $p;
    }

    public function test_broadcast_auth_rejects_unauthenticated_requests(): void
    {
        $this->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '12345.67890',
            'channel_name' => 'private-admin.orders',
        ])->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_only_order_owner_can_subscribe_to_private_order_channel(): void
    {
        $owner = $this->user('customer', 'owner@example.com', 'Owner');
        $other = $this->user('customer', 'other@example.com', 'Other');
        $admin = $this->user('admin', 'admin@example.com', 'Admin');
        $p = $this->product();

        $orderId = $this->as($owner)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $p->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        $channel = "private-orders.{$orderId}";
        $socketId = '123456.789012';
        $expectedSig = hash_hmac('sha256', "{$socketId}:{$channel}", 'test-reverb-secret');

        $this->as($owner)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => $socketId,
            'channel_name' => $channel,
        ])->assertOk()->assertJson(['auth' => "test-reverb-key:{$expectedSig}"]);

        $this->as($other)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => $socketId,
            'channel_name' => $channel,
        ])->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');

        $this->as($admin)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => $socketId,
            'channel_name' => $channel,
        ])->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');

        $this->as($owner)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => $socketId,
            'channel_name' => 'private-orders.999999',
        ])->assertForbidden();

        $this->as($owner)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => $socketId,
            'channel_name' => 'private-orders.abc',
        ])->assertForbidden();

        $this->as($owner)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => $socketId,
            'channel_name' => "orders.{$orderId}",
        ])->assertForbidden();
    }

    public function test_only_admin_can_subscribe_to_admin_orders_channel(): void
    {
        $customer = $this->user('customer', 'cust@example.com');
        $admin = $this->user('admin', 'boss@example.com');
        $socketId = '55555.11111';
        $channel = 'private-admin.orders';
        $expectedSig = hash_hmac('sha256', "{$socketId}:{$channel}", 'test-reverb-secret');

        $this->as($customer)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => $socketId,
            'channel_name' => $channel,
        ])->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');

        $this->as($admin)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => $socketId,
            'channel_name' => $channel,
        ])->assertOk()->assertJson(['auth' => "test-reverb-key:{$expectedSig}"]);
    }

    public function test_creating_order_broadcasts_order_created_event_to_admin_channel(): void
    {
        Event::fake([OrderCreatedBroadcast::class]);

        $customer = $this->user('customer', 'buyer@example.com', 'Buyer');
        $p = $this->product();

        $orderId = $this->as($customer)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $p->id, 'quantity' => 2]],
        ])->assertCreated()->json('data.id');

        Event::assertDispatched(OrderCreatedBroadcast::class, function (OrderCreatedBroadcast $event) use ($orderId) {
            $channels = array_map(fn ($ch) => $ch->name, $event->broadcastOn());

            return $event->orderId === $orderId
                && $event->broadcastAs() === 'order.created'
                && $channels === ['private-admin.orders']
                && $event->customerEmail === 'buyer@example.com'
                && $event->total === '80.00'
                && $event->status === 'pending';
        });
    }

    public function test_updating_order_status_broadcasts_to_customer_and_admin_channels(): void
    {
        Event::fake([OrderStatusChangedBroadcast::class]);

        $customer = $this->user('customer', 'buyer2@example.com');
        $admin = $this->user('admin', 'admin2@example.com');
        $p = $this->product();

        $orderId = $this->as($customer)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $p->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        $this->as($admin)->patchJson("/api/v1/orders/{$orderId}/status", ['status' => 'confirmed'])
            ->assertOk();

        Event::assertDispatched(OrderStatusChangedBroadcast::class, function (OrderStatusChangedBroadcast $event) use ($orderId) {
            $channels = array_map(fn ($ch) => $ch->name, $event->broadcastOn());

            return $event->orderId === $orderId
                && $event->from === 'pending'
                && $event->to === 'confirmed'
                && $event->broadcastAs() === 'order.status_changed'
                && in_array("private-orders.{$orderId}", $channels, true)
                && in_array('private-admin.orders', $channels, true);
        });
    }

    public function test_realtime_ui_pages_serve_html_with_websocket_csp(): void
    {
        $this->get('/track')->assertOk()->assertHeader('Content-Security-Policy',
            "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self' ws: wss:; frame-ancestors 'none'");

        $this->get('/admin')->assertOk()->assertHeader('Content-Security-Policy',
            "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self' ws: wss:; frame-ancestors 'none'");
    }
}
