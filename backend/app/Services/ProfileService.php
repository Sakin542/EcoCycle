<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * The signed-in user's own profile. Role, permissions, status and email are
 * deliberately not editable here (role changes: UserPolicy/RoleService;
 * email changes would need re-verification and are not supported yet).
 */
class ProfileService
{
    public const DISK = 'public';

    public const IMAGE_DIR = 'profile-images';

    /**
     * @param  array{name?: string, phone?: string}  $data
     */
    public function update(User $user, array $data, ?UploadedFile $image = null, bool $removeImage = false): User
    {
        $oldPath = $user->profile_image_path;
        $newPath = $image ? $this->storeImage($image) : null;

        try {
            DB::transaction(function () use ($user, $data, $newPath, $removeImage) {
                $user->fill(array_intersect_key($data, array_flip(['name', 'phone'])));

                if ($newPath !== null) {
                    $user->forceFill(['profile_image_path' => $newPath]);
                } elseif ($removeImage) {
                    $user->forceFill(['profile_image_path' => null]);
                }

                $user->save();
            });
        } catch (Throwable $e) {
            // The database was not updated: don't leave the new file orphaned.
            if ($newPath !== null) {
                Storage::disk(self::DISK)->delete($newPath);
            }
            throw $e;
        }

        // Only after the database points at the new image is the old one removed.
        if ($oldPath !== null && ($newPath !== null || $removeImage)) {
            Storage::disk(self::DISK)->delete($oldPath);
        }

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
        return $path ? Storage::disk(self::DISK)->url($path) : null;
    }

    /** Random file name (never the client's), extension from the detected MIME type. */
    private function storeImage(UploadedFile $image): string
    {
        $extension = match ($image->getMimeType()) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        return $image->storeAs(self::IMAGE_DIR, Str::uuid()->toString().'.'.$extension, self::DISK);
    }
}
