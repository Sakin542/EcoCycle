<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Exceptions\ApiException;
use App\Models\Role;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * User administration. Hierarchy rule: an actor may only manage users whose
 * highest role is below their own, and may only grant roles below their own.
 * Super Admins may manage anyone. Nobody may change their own roles or status.
 */
class UserService
{
    /**
     * @param  array{search?: string, role?: string, status?: string, sort?: string, per_page?: int}  $filters
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = User::query()->with('roles.permissions');

        if ($search = $filters['search'] ?? null) {
            $query->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"));
        }

        if ($role = $filters['role'] ?? null) {
            $query->whereHas('roles', fn ($q) => $q->where('slug', $role));
        }

        if ($status = $filters['status'] ?? null) {
            $query->where('status', $status);
        }

        $sort = $filters['sort'] ?? '-created_at';
        $query->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id');

        return $query->paginate($filters['per_page'] ?? config('ecocycle.pagination.default_per_page'));
    }

    /**
     * @param  array{name?: string, phone?: string|null, status?: string}  $data
     */
    public function update(User $actor, User $user, array $data): User
    {
        $this->ensureCanManage($actor, $user);

        if (array_key_exists('status', $data) && $actor->is($user)) {
            throw ApiException::forbidden('You cannot change the status of your own account.');
        }

        DB::transaction(function () use ($user, $data) {
            $user->fill(array_intersect_key($data, array_flip(['name', 'phone'])));

            if (array_key_exists('status', $data)) {
                $user->status = UserStatus::from($data['status']);
            }

            $user->save();

            if ($user->status === UserStatus::Suspended) {
                $user->tokens()->delete(); // Sign the user out everywhere.
            }
        });

        return $user->refresh()->load('roles.permissions');
    }

    /**
     * Replaces the user's roles with the given set.
     *
     * @param  list<string>  $roleSlugs
     */
    public function assignRoles(User $actor, User $user, array $roleSlugs): User
    {
        if ($actor->is($user)) {
            throw ApiException::forbidden('You cannot change your own roles.');
        }

        $this->ensureCanManage($actor, $user);

        $roles = Role::whereIn('slug', $roleSlugs)->get();

        if (! $actor->isSuperAdmin() && $roles->contains(fn (Role $r) => $r->level >= $actor->highestRoleLevel())) {
            throw ApiException::forbidden('You can only assign roles below your own.');
        }

        DB::transaction(fn () => $user->roles()->sync(
            $roles->mapWithKeys(fn (Role $r) => [$r->id => ['assigned_at' => now()]])->all()
        ));

        return $user->refresh()->load('roles.permissions');
    }

    private function ensureCanManage(User $actor, User $user): void
    {
        if ($actor->isSuperAdmin() || $actor->is($user)) {
            return;
        }

        if ($user->highestRoleLevel() >= $actor->highestRoleLevel()) {
            throw ApiException::forbidden('You can only manage users below your own role.');
        }
    }
}
