<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Enums\RoleSlug;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Collection;

/**
 * Who may see and change which users.
 *
 * Hierarchy: an actor may only manage users whose highest role is below
 * their own, and only grant roles below their own. Managing or granting an
 * administrator role also needs admins.manage (Super Admin only). Nobody may
 * change their own roles or status. Super Admins may manage everyone else.
 */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission(PermissionSlug::UsersView);
    }

    public function view(User $actor, User $user): bool
    {
        return $actor->is($user) || $actor->hasPermission(PermissionSlug::UsersView);
    }

    public function update(User $actor, User $user): Response
    {
        if (! $actor->hasPermission(PermissionSlug::UsersManage)) {
            return Response::deny();
        }

        return $actor->is($user) ? Response::allow() : $this->canManage($actor, $user);
    }

    public function updateStatus(User $actor, User $user): Response
    {
        if ($actor->is($user)) {
            return Response::deny('You cannot change the status of your own account.');
        }

        return $this->update($actor, $user);
    }

    /** @param Collection<int, Role> $roles the roles about to be granted */
    public function assignRoles(User $actor, User $user, Collection $roles): Response
    {
        if (! $actor->hasPermission(PermissionSlug::RolesAssign)) {
            return Response::deny();
        }

        if ($actor->is($user)) {
            return Response::deny('You cannot change your own roles.');
        }

        $manage = $this->canManage($actor, $user);
        if ($manage->denied() || $actor->isSuperAdmin()) {
            return $manage;
        }

        if ($roles->contains(fn (Role $r) => $r->level >= $actor->highestRoleLevel())) {
            return Response::deny('You can only assign roles below your own.');
        }

        if ($roles->contains(fn (Role $r) => $r->level >= RoleSlug::Admin->level())
            && ! $actor->hasPermission(PermissionSlug::AdminsManage)) {
            return Response::deny('Only a Super Admin can grant administrator roles.');
        }

        return Response::allow();
    }

    private function canManage(User $actor, User $user): Response
    {
        if ($actor->isSuperAdmin()) {
            return Response::allow();
        }

        if ($user->highestRoleLevel() >= $actor->highestRoleLevel()) {
            return Response::deny('You can only manage users below your own role.');
        }

        if ($user->highestRoleLevel() >= RoleSlug::Admin->level() && ! $actor->hasPermission(PermissionSlug::AdminsManage)) {
            return Response::deny('Only a Super Admin can manage administrators.');
        }

        return Response::allow();
    }
}
