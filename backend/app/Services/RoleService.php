<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Role lookups and assignment. Who may assign what is decided by
 * UserPolicy::assignRoles; this class only performs the change.
 */
class RoleService
{
    /** @return Collection<int, Role> */
    public function all(): Collection
    {
        return Role::with('permissions')->orderByDesc('level')->get();
    }

    /**
     * @param  list<string>  $slugs
     * @return Collection<int, Role>
     */
    public function findBySlugs(array $slugs): Collection
    {
        return Role::whereIn('slug', $slugs)->get();
    }

    /** Replaces the user's roles. */
    public function sync(User $user, Collection $roles): User
    {
        DB::transaction(fn () => $user->roles()->sync(
            $roles->mapWithKeys(fn (Role $r) => [$r->id => ['assigned_at' => now()]])->all()
        ));

        return $user->refresh()->load('roles.permissions');
    }
}
