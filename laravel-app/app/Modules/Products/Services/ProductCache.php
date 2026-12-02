<?php

namespace App\Modules\Products\Services;

use App\Modules\Products\Http\Resources\ProductResource;
use App\Modules\Products\Models\Product;
use Illuminate\Support\Facades\Cache;

class ProductCache
{
    private const VERSION_KEY = 'products:list:version';

    public function enabled(): bool
    {
        return config('perf.cache_enabled');
    }

    public function detail(int $id): array
    {
        $hit = true;
        $load = function () use ($id, &$hit) {
            $hit = false;

            return ProductResource::make($this->query()->findOrFail($id))->resolve();
        };

        $data = $this->enabled()
            ? Cache::remember("product:{$id}", config('perf.product_ttl'), $load)
            : $load();

        return [$data, $hit];
    }

    public function list(?string $category, int $perPage, int $page, array $query = []): array
    {
        $hit = true;
        $load = function () use ($category, $perPage, $page, $query, &$hit) {
            $hit = false;
            $paginator = $this->query()
                ->when($category, fn ($q, $c) => $q->where('category', $c))
                ->orderBy('id')
                ->paginate($perPage, ['*'], 'page', $page)
                ->appends($query);

            return ProductResource::collection($paginator)->response(request())->getData(true);
        };

        if (! $this->enabled()) {
            return [$load(), false];
        }

        $version = (int) Cache::get(self::VERSION_KEY, 0);
        $key = "products:list:v{$version}:".md5(json_encode([$category, $perPage, $page, $query]));

        return [Cache::remember($key, config('perf.list_ttl'), $load), $hit];
    }

    public function invalidate(int $id): void
    {
        Cache::forget("product:{$id}");
        Cache::increment(self::VERSION_KEY);
    }

    private function query()
    {
        return $this->enabled() ? Product::onWriteConnection() : Product::query();
    }
}
