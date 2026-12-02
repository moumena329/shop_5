<?php

namespace Database\Seeders;

use App\Modules\Products\Database\Seeders\ProductSeeder;
use App\Modules\Users\Database\Seeders\UserSeeder;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([UserSeeder::class, ProductSeeder::class]);
    }
}
