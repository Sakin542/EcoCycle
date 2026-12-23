<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The signed-in user's own profile. Role, permissions, status and email are
 * deliberately not editable here (role changes: UserPolicy/RoleService;
 * email changes would need re-verification and are not supported yet).
 */
class ProfileService
{
    public const DISK = PublicImageStorage::DISK;

    public const IMAGE_DIR = 'profile-images';

    public function __construct(private readonly PublicImageStorage $images) {}

    /**
     * @param  array{name?: string, phone?: string}  $data
     */
    public function update(User $user, array $data, ?UploadedFile $image = null, bool $removeImage = false): User
    {
        $this->images->replace($image, $removeImage, $user->profile_image_path, self::IMAGE_DIR, function (?string $newPath) use ($user, $data, $removeImage) {
            DB::transaction(function () use ($user, $data, $newPath, $removeImage) {
                $user->fill(array_intersect_key($data, array_flip(['name', 'phone'])));

                if ($newPath !== null) {
                    $user->forceFill(['profile_image_path' => $newPath]);
                } elseif ($removeImage) {
                    $user->forceFill(['profile_image_path' => null]);
                }

                $user->save();
            });
        });

        return $user->refresh()->load(['roles.permissions', 'addresses']);
    }

    /** Changes the password and signs out every other device (keeps the current token). */
    public function changePassword(User $user, string $newPassword): void
    {
        DB::transaction(function () use ($user, $newPassword) {
            $user->forceFill(['password' => $newPassword, 'remember_token' => Str::random(60)])->save();

            $current = $user->currentAccessToken();
            $user->tokens()
                ->when($current instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->id))
                ->delete();
        });
    }

    public function imageUrl(?string $path): ?string
    {
        return $this->images->url($path);
    }
}
