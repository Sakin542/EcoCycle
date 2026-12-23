<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores user-facing images (profile photos, category and item images) on the
 * public disk, served by Laravel at /media/... (see config/filesystems.php).
 * File names are random UUIDs; the client's name is never used, and the
 * extension comes from the detected MIME type, not the upload.
 */
class PublicImageStorage
{
    public const DISK = 'public';

    public function store(UploadedFile $image, string $directory): string
    {
        $extension = match ($image->getMimeType()) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        return $image->storeAs($directory, Str::uuid()->toString().'.'.$extension, self::DISK);
    }

    public function delete(?string $path): void
    {
        if ($path !== null && $path !== '') {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    public function url(?string $path): ?string
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(self::DISK);

        return $path ? $disk->url($path) : null;
    }

    /**
     * Runs $save with the new image path (or null). If $save throws, the new file is
     * removed; once it succeeds, the old file is removed if it was replaced or cleared.
     *
     * @template T
     *
     * @param  callable(?string $newPath): T  $save
     * @return T
     */
    public function replace(?UploadedFile $image, bool $remove, ?string $oldPath, string $directory, callable $save): mixed
    {
        $newPath = $image ? $this->store($image, $directory) : null;

        try {
            $result = $save($newPath);
        } catch (\Throwable $e) {
            $this->delete($newPath);
            throw $e;
        }

        if ($oldPath !== null && ($newPath !== null || $remove)) {
            $this->delete($oldPath);
        }

        return $result;
    }
}
