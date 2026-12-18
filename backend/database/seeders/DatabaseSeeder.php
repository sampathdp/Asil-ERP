<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Production: only reference data. Create the first owner account with
     * `php artisan erp:create-super-admin`.
     */
    public function run(): void
    {
        $this->call(FoundationSeeder::class);

        if (app()->environment(['local', 'testing'])) {
            $this->call(DemoUsersSeeder::class);
        }
    }
}
