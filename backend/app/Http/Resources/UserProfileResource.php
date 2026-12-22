<?php

namespace App\Http\Resources;

use App\Models\Role;
use App\Models\User;
use App\Services\ProfileService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in user's own profile. Never includes the password, tokens or
 * the storage path of the image (only its public URL).
 *
 * @mixin User
 */
class UserProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'profile_image_url' => app(ProfileService::class)->imageUrl($this->profile_image_path),
            'role' => $this->whenLoaded('roles', fn () => $this->primaryRole()?->slug),
            'role_name' => $this->whenLoaded('roles', fn () => $this->primaryRole()?->name),
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->sortByDesc('level')
                ->map(fn (Role $r) => ['slug' => $r->slug, 'name' => $r->name])->values()),
            'permissions' => $this->whenLoaded('roles', fn () => $this->permissionSlugs()),
            'status' => $this->status?->value,
            'email_verified' => $this->email_verified_at !== null,
            'email_verified_at' => $this->email_verified_at?->toIso8601String(),
            'addresses' => AddressResource::collection($this->whenLoaded('addresses',
                fn () => $this->addresses->sortByDesc('is_default')->values())),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
