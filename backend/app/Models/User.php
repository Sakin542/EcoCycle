<?php

namespace App\Models;

use App\Enums\PermissionSlug;
use App\Enums\RoleSlug;
use App\Enums\UserStatus;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * Status and roles are deliberately not mass assignable: they change only
     * through UserService, which enforces the role hierarchy.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
        ];
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    /** @param string $token */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)->withPivot('assigned_at');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function hasRole(RoleSlug|string ...$roles): bool
    {
        $wanted = array_map(fn ($r) => $r instanceof RoleSlug ? $r->value : $r, $roles);

        return $this->loadedRoles()->whereIn('slug', $wanted)->isNotEmpty();
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(RoleSlug::SuperAdmin);
    }

    /** Super Admins hold every permission, including ones added later. */
    public function hasPermission(PermissionSlug|string $permission): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $slug = $permission instanceof PermissionSlug ? $permission->value : $permission;

        return $this->permissionSlugs()->contains($slug);
    }

    /** @return \Illuminate\Support\Collection<int, string> */
    public function permissionSlugs(): \Illuminate\Support\Collection
    {
        return $this->loadedRoles()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('slug'))
            ->unique()
            ->values();
    }

    public function highestRoleLevel(): int
    {
        return (int) $this->loadedRoles()->max('level');
    }

    /** The highest-level role, shown as the user's role in the UI. */
    public function primaryRole(): ?Role
    {
        return $this->loadedRoles()->sortByDesc('level')->first();
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /** @return Collection<int, Role> */
    protected function loadedRoles(): Collection
    {
        return $this->loadMissing('roles.permissions')->roles;
    }
}
