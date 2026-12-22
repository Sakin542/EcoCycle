<?php

namespace Database\Seeders;

use App\Enums\PermissionSlug;
use App\Enums\RoleSlug;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Creates every role and permission from the enums and grants permissions.
 * Safe to re-run: it updates existing rows instead of duplicating them.
 */
class RolePermissionSeeder extends Seeder
{
    /**
     * Permissions per role. Super Admin is not listed: it passes every
     * permission check (see User::hasPermission) and is synced to all below.
     *
     * @var array<string, list<PermissionSlug>>
     */
    private const GRANTS = [
        'admin' => [
            PermissionSlug::UsersView,
            PermissionSlug::UsersManage,
            PermissionSlug::RolesAssign,
            PermissionSlug::WasteCategoriesManage,
            PermissionSlug::DashboardViewSystem,
        ],
        'recycling_center_manager' => [],
        'collection_agent' => [],
        'resident' => [],
    ];

    public function run(): void
    {
        DB::transaction(function () {
            $permissions = collect(PermissionSlug::cases())->mapWithKeys(fn (PermissionSlug $p) => [
                $p->value => Permission::updateOrCreate(
                    ['slug' => $p->value],
                    ['name' => $p->label(), 'group' => $p->group()],
                ),
            ]);

            foreach (RoleSlug::cases() as $roleSlug) {
                $role = Role::updateOrCreate(
                    ['slug' => $roleSlug->value],
                    ['name' => $roleSlug->label(), 'level' => $roleSlug->level()],
                );

                $granted = $roleSlug === RoleSlug::SuperAdmin
                    ? $permissions->values()
                    : collect(self::GRANTS[$roleSlug->value])->map(fn (PermissionSlug $p) => $permissions[$p->value]);

                $role->permissions()->sync($granted->pluck('id'));
            }
        });
    }
}
