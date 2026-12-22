<?php

namespace Database\Seeders;

use App\Enums\RoleSlug;
use App\Enums\UserStatus;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LOCAL ONLY: verified test accounts for every role (plus a few extra
 * residents and agents for sample data). Refuses to run outside APP_ENV=local. Existing accounts are
 * left untouched (their passwords are never reset).
 *
 * Password: DEV_SEED_PASSWORD from .env, or a random one printed once.
 */
class DevelopmentUserSeeder extends Seeder
{
    public const ACCOUNTS = [
        'superadmin@ecocycle.test' => ['Dev Super Admin', RoleSlug::SuperAdmin, '+8801700000000'],
        'admin@ecocycle.test' => ['EcoCycle Admin', RoleSlug::Admin, '+8801700000001'],
        'manager@ecocycle.test' => ['Recycling Center Manager', RoleSlug::RecyclingCenterManager, '+8801700000002'],
        'agent@ecocycle.test' => ['Collection Agent', RoleSlug::CollectionAgent, '+8801700000003'],
        'resident@ecocycle.test' => ['Test Resident', RoleSlug::Resident, '+8801700000004'],
        'agent2@ecocycle.test' => ['Second Collection Agent', RoleSlug::CollectionAgent, '+8801700000005'],
        'resident2@ecocycle.test' => ['Second Resident', RoleSlug::Resident, '+8801700000006'],
        'resident3@ecocycle.test' => ['Third Resident', RoleSlug::Resident, '+8801700000007'],
    ];

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('DevelopmentUserSeeder only runs when APP_ENV=local; skipped.');

            return;
        }

        $missing = array_filter(array_keys(self::ACCOUNTS), fn ($email) => ! User::withTrashed()->where('email', $email)->exists());

        if ($missing === []) {
            return;
        }

        $password = config('ecocycle.dev_seed_password') ?: Str::password(16, symbols: false);

        DB::transaction(function () use ($missing, $password) {
            foreach ($missing as $email) {
                [$name, $role, $phone] = self::ACCOUNTS[$email];

                $user = new User(['name' => $name, 'email' => $email, 'phone' => $phone, 'password' => $password]);
                $user->status = UserStatus::Active;
                $user->email_verified_at = now();
                $user->save();

                $user->roles()->attach(Role::where('slug', $role->value)->firstOrFail(), ['assigned_at' => now()]);
            }
        });

        $this->command?->info('Development accounts created: '.implode(', ', $missing));

        if (! config('ecocycle.dev_seed_password')) {
            $this->command?->warn("Generated password (shown once): {$password}");
        }
    }
}
