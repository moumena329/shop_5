<?php

namespace App\Shared\Warehouse;

use App\Shared\Contracts\WarehouseGateway;
use App\Shared\Exceptions\ApiException;
use App\Shared\Observability\CorrelationContext;
use App\Shared\Observability\MetricsCollector;
use Grpc\ChannelCredentials;
use Illuminate\Support\Facades\Log;
use Warehouse\V1\GetStockRequest;
use Warehouse\V1\ReleaseStockRequest;
use Warehouse\V1\ReserveStockRequest;
use Warehouse\V1\SetStockRequest;
use Warehouse\V1\StockItem;

final class WarehouseGrpcClient implements WarehouseGateway
{
    private const STATUS_OK = 0;
    private const STATUS_DEADLINE_EXCEEDED = 4;
    private const STATUS_UNAVAILABLE = 14;

    private ?WarehouseClient $client = null;

    public function __construct(private readonly string $address, private readonly int $timeoutMs)
    {
    }

    public function getStock(int $productId): int
    {
        $res = $this->call('GetStock', fn (WarehouseClient $c, array $meta) => $c->GetStock(
            (new GetStockRequest())->setProductId($productId), $meta, $this->options()));

        return $res->getQuantity();
    }

    public function setStock(int $productId, int $quantity): void
    {
        $this->call('SetStock', fn (WarehouseClient $c, array $meta) => $c->SetStock(
            (new SetStockRequest())->setProductId($productId)->setQuantity($quantity), $meta, $this->options()));
    }

    public function reserve(string $reservationId, array $items): void
    {
        $request = (new ReserveStockRequest())->setReservationId($reservationId);
        $list = [];
        foreach ($items as $productId => $quantity) {
            $list[] = (new StockItem())->setProductId((int) $productId)->setQuantity((int) $quantity);
        }
        $request->setItems($list);

        $res = $this->call('ReserveStock', fn (WarehouseClient $c, array $meta) => $c->ReserveStock($request, $meta, $this->options()));

        if (! $res->getSuccess()) {
            $shortages = [];
            foreach ($res->getShortages() as $s) {
                $shortages[] = [
                    'product_id' => $s->getProductId(),
                    'requested' => $s->getRequested(),
                    'available' => $s->getAvailable(),
                ];
            }
            throw ApiException::insufficientStock($shortages);
        }
    }

    public function release(string $reservationId): void
    {
        $this->call('ReleaseStock', fn (WarehouseClient $c, array $meta) => $c->ReleaseStock(
            (new ReleaseStockRequest())->setReservationId($reservationId), $meta, $this->options()));
    }

    private function client(): WarehouseClient
    {
        return $this->client ??= new WarehouseClient($this->address, [
            'credentials' => ChannelCredentials::createInsecure(),
        ]);
    }

    private function options(): array
    {
        return ['timeout' => $this->timeoutMs * 1000];
    }

    private function call(string $method, callable $fn): mixed
    {
        $metadata = [];
        if (app()->bound(CorrelationContext::class)) {
            $cid = app(CorrelationContext::class)->getOrNull();
            if ($cid !== null && $cid !== '') {
                $metadata['x-correlation-id'] = [$cid];
            }
        }

        $startedAt = hrtime(true);
        [$response, $status] = $fn($this->client(), $metadata)->wait();
        $durationSec = max(0.0, (hrtime(true) - $startedAt) / 1_000_000_000);
        $ok = $status->code === self::STATUS_OK;

        if (app()->bound(MetricsCollector::class)) {
            app(MetricsCollector::class)->recordWarehouseCall($method, $ok, $durationSec, $ok ? null : (int) $status->code);
        }

        if ($ok) {
            Log::info('warehouse gRPC call completed', [
                'event' => 'warehouse.grpc',
                'method' => $method,
                'status' => 'OK',
                'duration_ms' => round($durationSec * 1000, 2),
            ]);

            return $response;
        }

        Log::warning('warehouse gRPC call failed', [
            'event' => 'warehouse.grpc.error',
            'method' => $method,
            'code' => $status->code,
            'details' => $status->details ?? null,
            'duration_ms' => round($durationSec * 1000, 2),
        ]);

        throw match ($status->code) {
            self::STATUS_DEADLINE_EXCEEDED => ApiException::warehouseTimeout(),
            default => ApiException::warehouseUnavailable(),
        };
    }
}
