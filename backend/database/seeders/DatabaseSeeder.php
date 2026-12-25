<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * All seeders are idempotent: re-running updates rows instead of duplicating
 * them, and never doubles ledger entries.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Reference data: every environment.
        $this->call([
            RolePermissionSeeder::class,
            WasteCategorySeeder::class,
            WasteItemSeeder::class,
            SuperAdminSeeder::class,
            PickupTimeSlotSeeder::class,
            ModerationWordSeeder::class,
        ]);

        // Sample accounts and data: local development only.
        if (app()->environment('local')) {
            $this->call([
                DevelopmentUserSeeder::class,
                DevelopmentDataSeeder::class,
            ]);
        }
    }
}
