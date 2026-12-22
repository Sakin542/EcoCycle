<?php

namespace Database\Seeders;

use App\Enums\RoleSlug;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Creates the first Super Admin from SUPER_ADMIN_EMAIL / SUPER_ADMIN_PASSWORD.
 * Credentials never live in code; with either value missing, it does nothing.
 */
class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $config = config('ecocycle.super_admin');

        if (blank($config['email']) || blank($config['password'])) {
            $this->command?->warn('SUPER_ADMIN_EMAIL or SUPER_ADMIN_PASSWORD is not set; skipping Super Admin (optional).');

            return;
        }

        if (strlen($config['password']) < 12) {
            $this->command?->error('SUPER_ADMIN_PASSWORD must be at least 12 characters; skipping Super Admin.');

            return;
        }

        DB::transaction(function () use ($config) {
            $user = User::firstOrNew(['email' => $config['email']]);

            if (! $user->exists) {
                $user->fill(['name' => $config['name'], 'password' => $config['password']]);
                $user->email_verified_at = now();
                $user->save();
            }

            $user->roles()->syncWithoutDetaching(
                Role::where('slug', RoleSlug::SuperAdmin->value)->firstOrFail()
            );
        });

        $this->command?->info("Super Admin ready: {$config['email']}");
    }
}
