<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * User administration queries and updates. Authorization (role hierarchy,
 * no self-suspension) is enforced by UserPolicy before these methods run.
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
    public function update(User $user, array $data): User
    {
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
}
