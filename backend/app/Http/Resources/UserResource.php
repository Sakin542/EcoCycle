<?php

namespace App\Http\Resources;

use App\Models\Role;
use App\Models\User;
use App\Services\ProfileService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    /** Set by withPermissions() for the signed-in user's own profile. */
    private bool $includePermissions = false;

    public function withPermissions(): static
    {
        $this->includePermissions = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'profile_image_url' => app(ProfileService::class)->imageUrl($this->profile_image_path),
            'status' => $this->status?->value,
            // Highest-level role slug, for display; `roles` is the full list.
            'role' => $this->whenLoaded('roles', fn () => $this->primaryRole()?->slug),
            'roles' => $this->whenLoaded('roles', fn () => $this->roles
                ->sortByDesc('level')
                ->map(fn (Role $role) => ['slug' => $role->slug, 'name' => $role->name])
                ->values()),
            'permissions' => $this->when($this->includePermissions, fn () => $this->permissionSlugs()),
            'email_verified' => $this->email_verified_at !== null,
            'email_verified_at' => $this->email_verified_at?->toIso8601String(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
