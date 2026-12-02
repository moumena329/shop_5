<?php

namespace App\Shared\DTO;

final class ProductSnapshot
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $price,
    ) {
    }
}
