<?php

namespace Tests\Support;

use App\Shared\Contracts\WarehouseGateway;
use App\Shared\Exceptions\ApiException;

class FakeWarehouse implements WarehouseGateway
{
    public array $stock = [];
    public array $reservations = [];
    public bool $down = false;

    public function getStock(int $productId): int { $this->guard(); return $this->stock[$productId] ?? 0; }
    public function setStock(int $productId, int $quantity): void { $this->guard(); $this->stock[$productId] = $quantity; }

    public function reserve(string $reservationId, array $items): void
    {
        $this->guard();
        $short = [];
        foreach ($items as $id => $q) {
            if (($this->stock[$id] ?? 0) < $q) {
                $short[] = ['product_id' => $id, 'requested' => $q, 'available' => $this->stock[$id] ?? 0];
            }
        }
        if ($short) { throw ApiException::insufficientStock($short); }
        foreach ($items as $id => $q) { $this->stock[$id] -= $q; }
        $this->reservations[$reservationId] = $items;
    }

    public function release(string $reservationId): void
    {
        foreach ($this->reservations[$reservationId] ?? [] as $id => $q) { $this->stock[$id] += $q; }
        unset($this->reservations[$reservationId]);
    }

    private function guard(): void { if ($this->down) { throw ApiException::warehouseUnavailable(); } }
}
