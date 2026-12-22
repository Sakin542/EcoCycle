<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** All seeders are idempotent: re-running updates rows instead of duplicating them. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolePermissionSeeder::class,
            WasteCategorySeeder::class,
            SuperAdminSeeder::class,
        ]);

        if (app()->environment('local')) {
            $this->call(DevelopmentUserSeeder::class);
        }
    }
}
