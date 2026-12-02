<?php

namespace App\Modules\Users;

use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserDirectoryService;
use App\Shared\Contracts\UserDirectory;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class UsersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config([
            'auth.guards.api' => ['driver' => 'jwt', 'provider' => 'users'],
            'auth.providers.users.model' => User::class,
            'auth.defaults.guard' => 'api',
        ]);

        $this->app->bind(UserDirectory::class, UserDirectoryService::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/migrations');
        Route::prefix('api/v1')->middleware('api')->group(__DIR__.'/routes.php');
    }
}
