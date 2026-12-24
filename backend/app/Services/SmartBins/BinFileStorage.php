<?php

namespace App\Services\SmartBins;

use App\Support\CleanImage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Bin and problem photos (STEP 14) on the PRIVATE disk, opened through short-lived signed
 * links. The type is read from the file's bytes, and the name is a random UUID. STEP 15: every
 * photo is re-encoded, which removes its location data and anything hidden in the file.
 */
class BinFileStorage
{
    public function store(UploadedFile $file, string $folder, string $field = 'photo'): string
    {
        // STEP 15: decoded and re-encoded, so location data (EXIF GPS) never reaches the disk.
        [$bytes, $extension] = CleanImage::from($file, $field, (int) config('ecocycle.smart_bins.max_photo_kb'));
        $path = trim($folder, '/').'/'.Str::uuid().'.'.$extension;
        Storage::disk('local')->put($path, $bytes);

        return $path;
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
