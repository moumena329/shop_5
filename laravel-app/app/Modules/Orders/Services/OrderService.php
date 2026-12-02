<?php

namespace App\Modules\Orders\Services;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Shared\Contracts\ProductCatalog;
use App\Shared\Contracts\WarehouseGateway;
use App\Shared\Events\OrderPlaced;
use App\Shared\Events\OrderStatusChanged;
use App\Shared\Exceptions\ApiException;
use App\Shared\Observability\CorrelationContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class OrderService
{
    public function __construct(
        private readonly ProductCatalog $catalog,
        private readonly WarehouseGateway $warehouse,
    ) {
    }

    public function create(int $userId, array $items): Order
    {
        $wanted = [];
        foreach ($items as $item) {
            $wanted[$item['product_id']] = ($wanted[$item['product_id']] ?? 0) + $item['quantity'];
        }
        ksort($wanted);

        $products = $this->catalog->findMany(array_keys($wanted));
        $missing = array_diff(array_keys($wanted), array_keys($products));
        if ($missing) {
            throw ApiException::unknownProducts($missing);
        }

        $reservationId = (string) Str::uuid();

        try {
            $this->warehouse->reserve($reservationId, $wanted);
        } catch (ApiException $e) {
            if ($e->errorCode === 'WAREHOUSE_TIMEOUT') {
                $this->releaseQuietly($reservationId);
            }
            throw $e;
        }

        try {
            $order = DB::transaction(function () use ($userId, $wanted, $products, $reservationId) {
                $total = '0.00';
                foreach ($wanted as $productId => $qty) {
                    $total = bcadd($total, bcmul($products[$productId]->price, (string) $qty, 2), 2);
                }

                $order = new Order();
                $order->user_id = $userId;
                $order->status = OrderStatus::Pending;
                $order->total = $total;
                $order->reservation_id = $reservationId;
                $order->save();

                foreach ($wanted as $productId => $qty) {
                    $item = new OrderItem();
                    $item->order_id = $order->id;
                    $item->product_id = $productId;
                    $item->product_name = $products[$productId]->name;
                    $item->unit_price = $products[$productId]->price;
                    $item->quantity = $qty;
                    $item->save();
                }

                return $order;
            });
        } catch (Throwable $e) {
            $this->releaseQuietly($reservationId);
            throw $e;
        }

        $order->load('items');

        $correlationId = app()->bound(CorrelationContext::class)
            ? app(CorrelationContext::class)->getOrNull()
            : null;

        Log::info('Order created and stock reserved', [
            'event' => 'order.created',
            'order_id' => $order->id,
            'user_id' => $userId,
            'reservation_id' => $reservationId,
            'total' => (string) $order->total,
        ]);

        try {
            $itemSummaries = $order->items->map(fn (OrderItem $i) => [
                'product_id' => $i->product_id,
                'product_name' => $i->product_name,
                'unit_price' => (string) $i->unit_price,
                'quantity' => $i->quantity,
            ])->values()->all();

            event(new OrderPlaced(
                orderId: $order->id,
                userId: $userId,
                total: (string) $order->total,
                status: $order->status->value,
                items: $itemSummaries,
                createdAt: $order->created_at?->toIso8601String() ?? now()->toIso8601String(),
                correlationId: $correlationId,
            ));
        } catch (Throwable $e) {
            Log::error('OrderPlaced listener failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }

        return $order;
    }

    public function updateStatus(Order $order, OrderStatus $to): Order
    {
        $from = $order->status;

        $order = DB::transaction(function () use ($order, $to, &$from) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (! in_array($to, $from->allowedNext(), true)) {
                throw ApiException::invalidTransition(
                    $from->value, $to->value, array_map(fn ($s) => $s->value, $from->allowedNext()));
            }

            if ($to === OrderStatus::Cancelled) {
                $this->warehouse->release($locked->reservation_id);
            }

            $locked->status = $to;
            $locked->save();

            return $locked;
        });

        try {
            event(new OrderStatusChanged($order->id, $order->user_id, $from->value, $to->value));
        } catch (Throwable $e) {
            Log::error('OrderStatusChanged listener failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }

        return $order->load('items');
    }

    private function releaseQuietly(string $reservationId): void
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $this->warehouse->release($reservationId);

                return;
            } catch (Throwable $e) {
                usleep(200_000);
            }
        }
        Log::critical('Failed to release stock reservation', ['reservation_id' => $reservationId]);
    }
}
