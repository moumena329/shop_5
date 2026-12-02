<?php

namespace App\Modules\Products;

use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\ProductCache;
use App\Modules\Products\Services\ProductCatalogService;
use App\Modules\Products\Services\ProductObserver;
use App\Shared\Contracts\ProductCatalog;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ProductsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProductCatalog::class, ProductCatalogService::class);
        $this->app->singleton(ProductCache::class);
    }

    public function boot(): void
    {
        Product::observe(ProductObserver::class);
        $this->loadMigrationsFrom(__DIR__.'/Database/migrations');
        Route::prefix('api/v1')->middleware('api')->group(__DIR__.'/routes.php');
    }
}
