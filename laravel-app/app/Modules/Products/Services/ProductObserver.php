<?php

namespace App\Modules\Products\Services;

use App\Modules\Products\Models\Product;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

class ProductObserver implements ShouldHandleEventsAfterCommit
{
    public bool $afterCommit = true;

    public function __construct(private readonly ProductCache $cache)
    {
    }

    public function saved(Product $product): void
    {
        $this->cache->invalidate($product->id);
    }

    public function deleted(Product $product): void
    {
        $this->cache->invalidate($product->id);
    }
}
