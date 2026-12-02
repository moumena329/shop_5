<?php

namespace App\Modules\Users\Database\Seeders;

use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            ['Admin', 'admin@example.com', 'Admin@12345', User::ROLE_ADMIN],
            ['Customer One', 'customer1@example.com', 'Customer@123', User::ROLE_CUSTOMER],
            ['Customer Two', 'customer2@example.com', 'Customer@123', User::ROLE_CUSTOMER],
        ];

        foreach ($accounts as [$name, $email, $password, $role]) {
            $user = User::firstOrNew(['email' => $email]);
            if (! $user->exists) {
                $user->fill(['name' => $name, 'password' => $password]);
                $user->role = $role;
                $user->save();
            }
        }
    }
}
