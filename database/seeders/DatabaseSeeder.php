<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Creates the first admin account. Credentials come from ADMIN_EMAIL / ADMIN_PASSWORD
     * in .env; change the password after the first sign-in.
     */
    public function run(): void
    {
        User::firstOrCreate(
            ['email' => env('ADMIN_EMAIL', 'admin@shomoysoft.com')],
            [
                'name' => env('ADMIN_NAME', 'Shomoysoft Admin'),
                'password' => env('ADMIN_PASSWORD', 'password'),
                'role' => UserRole::Admin,
                'email_verified_at' => now(),
            ],
        );
    }
}
