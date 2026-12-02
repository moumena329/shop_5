<?php

namespace App\Shared\Contracts;

use App\Shared\DTO\ProductSnapshot;

interface ProductCatalog
{
    public function findMany(array $ids): array;
}
