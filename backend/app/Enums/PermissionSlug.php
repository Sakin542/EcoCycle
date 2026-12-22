<?php

namespace App\Enums;

/**
 * Fine-grained abilities checked by the `permission` middleware. Add a case
 * here, then grant it to roles in RolePermissionSeeder.
 */
enum PermissionSlug: string
{
    case UsersView = 'users.view';
    case UsersManage = 'users.manage';
    case RolesAssign = 'roles.assign';
    case WasteCategoriesManage = 'waste-categories.manage';
    case DashboardViewSystem = 'dashboard.view-system';

    public function label(): string
    {
        return match ($this) {
            self::UsersView => 'View users',
            self::UsersManage => 'Update users and their status',
            self::RolesAssign => 'Assign roles to users',
            self::WasteCategoriesManage => 'Create, update and delete waste categories',
            self::DashboardViewSystem => 'View system-wide dashboard statistics',
        };
    }

    public function group(): string
    {
        return explode('.', $this->value)[0];
    }
}
