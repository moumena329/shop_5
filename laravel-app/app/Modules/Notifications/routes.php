<?php

use App\Modules\Notifications\Http\Controllers\NotificationController;
use App\Shared\Http\Controllers\BroadcastAuthController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->group(function () {
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('broadcasting/auth', BroadcastAuthController::class);
});
