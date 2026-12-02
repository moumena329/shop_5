<?php

namespace App\Shared\Contracts;

use App\Shared\Exceptions\ApiException;

interface WarehouseGateway
{
    public function getStock(int $productId): int;

    public function setStock(int $productId, int $quantity): void;

    public function reserve(string $reservationId, array $items): void;

    public function release(string $reservationId): void;
}
