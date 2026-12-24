<?php

namespace App\Services\SmartBins;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Bin and problem photos (STEP 14) on the PRIVATE disk, opened through short-lived signed
 * links. The type is read from the file's bytes, and the name is a random UUID.
 */
class BinFileStorage
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function store(UploadedFile $file, string $folder, string $field = 'photo'): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '';
        if (! isset(self::TYPES[$mime]) || @imagecreatefromstring((string) file_get_contents($file->getRealPath())) === false) {
            throw ValidationException::withMessages([$field => 'The photo must be a JPG, PNG or WebP image.']);
        }

        return $file->storeAs($folder, Str::uuid().'.'.self::TYPES[$mime], 'local');
    }

    public function link(?string $path): ?string
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');

        return $disk->temporaryUrl($path, now()->addMinutes((int) config('ecocycle.smart_bins.file_link_minutes')));
    }

    public function delete(?string $path): void
    {
        if ($path) {
            Storage::disk('local')->delete($path);
        }
    }
}
