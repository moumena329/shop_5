<?php

namespace App\Modules\Products\Services;

use App\Modules\Products\Models\Product;
use App\Shared\Contracts\ProductCatalog;
use App\Shared\DTO\ProductSnapshot;

class ProductCatalogService implements ProductCatalog
{
    public function findMany(array $ids): array
    {
        $result = [];
        foreach (Product::whereIn('id', $ids)->get(['id', 'name', 'price']) as $p) {
            $result[$p->id] = new ProductSnapshot($p->id, $p->name, (string) $p->price);
        }

        return $result;
    }
}
