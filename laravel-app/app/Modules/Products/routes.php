<?php

use App\Modules\Products\Http\Controllers\ProductController;
use Illuminate\Support\Facades\Route;

Route::middleware('cache.headers:public;max_age=0;etag')->group(function () {
    Route::get('products', [ProductController::class, 'index']);
    Route::get('products/{product}', [ProductController::class, 'show'])->whereNumber('product');
});

Route::middleware(['auth:api', 'role:admin'])->group(function () {
    Route::post('products', [ProductController::class, 'store']);
    Route::patch('products/{product}', [ProductController::class, 'update'])->whereNumber('product');
    Route::put('products/{product}/stock', [ProductController::class, 'updateStock'])->whereNumber('product');
});
