<?php

namespace App\Services;

use App\Jobs\AnalyzeWasteReportImage;
use App\Models\WasteReport;
use App\Models\WasteReportImage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Report photos. They can show people, homes and number plates, so they are kept on
 * the private `local` disk (storage/app/private, never web-served directly) and only
 * reachable through short-lived signed URLs handed out to people allowed to see the report.
 *
 * Every upload is decoded and re-encoded with GD. That proves the file really is an
 * image, drops anything appended to it, and strips EXIF metadata such as the camera's
 * GPS position and device details. Large photos are scaled down to MAX_EDGE.
 */
class WasteReportImageService
{
    public const DISK = 'local';

    public const DIR = 'waste-reports';

    public const MAX_IMAGES = 5;

    public const MAX_KB = 5120;

    public const MAX_EDGE = 2048;

    public const URL_TTL_MINUTES = 30;

    public function __construct(private readonly VisionClient $vision) {}

    /** @var array<string, string> mime => extension */
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /**
     * Stores the files and returns the paths written, so a caller can remove them if
     * its database transaction fails.
     *
     * @param  list<UploadedFile>  $files
     * @return list<string>
     */
    public function attach(WasteReport $report, array $files): array
    {
        $written = [];

        try {
            foreach ($files as $i => $file) {
                [$path, $mime, $size, $width, $height] = $this->storeClean($report, $file, $i);
                $written[] = $path;

                $image = $report->images()->create([
                    'file_path' => $path,
                    'original_filename' => $this->safeName($file->getClientOriginalName()),
                    'mime_type' => $mime,
                    'file_size' => $size,
                    'width' => $width,
                    'height' => $height,
                    'uploaded_at' => now(),
                ]);

                // AI analysis (STEP 08b) runs on the queue once the upload is committed.
                if ($this->vision->enabled()) {
                    AnalyzeWasteReportImage::dispatch($image->id)->afterCommit();
                }
            }
        } catch (\Throwable $e) {
            $this->deleteFiles($written);
            throw $e;
        }

        return $written;
    }

    public function delete(WasteReportImage $image): void
    {
        $path = $image->file_path;
        $image->delete();
        $this->deleteFiles([$path]);
    }

    /** @param list<string> $paths */
    public function deleteFiles(array $paths): void
    {
        $paths = array_filter($paths);
        if ($paths) {
            Storage::disk(self::DISK)->delete($paths);
        }
    }

    public function url(WasteReportImage $image): ?string
    {
        if (! Storage::disk(self::DISK)->exists($image->file_path)) {
            return null;
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(self::DISK);

        return $disk->temporaryUrl($image->file_path, now()->addMinutes(self::URL_TTL_MINUTES));
    }

    /** @return array{0: string, 1: string, 2: int, 3: int, 4: int} path, mime, bytes, width, height */
    private function storeClean(WasteReport $report, UploadedFile $file, int $index): array
    {
        $mime = $file->getMimeType();
        $bytes = @file_get_contents($file->getRealPath());
        $source = $bytes !== false && isset(self::TYPES[$mime]) ? @imagecreatefromstring($bytes) : false;

        if ($source === false) {
            throw ValidationException::withMessages(["images.{$index}" => 'This file is not a readable JPG, PNG or WebP image.']);
        }

        $source = $this->applyOrientation($source, $mime, $file->getRealPath());
        $image = $this->scaleDown($source);

        ob_start();
        match ($mime) {
            'image/png' => (function () use ($image) {
                imagesavealpha($image, true);
                imagepng($image, null, 6);
            })(),
            'image/webp' => imagewebp($image, null, 82),
            default => imagejpeg($image, null, 85),
        };
        $encoded = (string) ob_get_clean();
        $width = imagesx($image);
        $height = imagesy($image);
        imagedestroy($image);

        $path = self::DIR.'/'.$report->id.'/'.Str::uuid()->toString().'.'.self::TYPES[$mime];
        Storage::disk(self::DISK)->put($path, $encoded);

        return [$path, $mime, strlen($encoded), $width, $height];
    }

    /** Phone photos are often stored sideways with an EXIF rotation flag; bake it in before EXIF is dropped. */
    private function applyOrientation(\GdImage $image, string $mime, string $path): \GdImage
    {
        if ($mime !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $image;
        }

        $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => null,
        };

        if ($rotated instanceof \GdImage) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }

    private function scaleDown(\GdImage $image): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $longest = max($width, $height);

        if ($longest <= self::MAX_EDGE) {
            return $image;
        }

        $ratio = self::MAX_EDGE / $longest;
        $scaled = imagescale($image, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
        if ($scaled instanceof \GdImage) {
            imagedestroy($image);

            return $scaled;
        }

        return $image;
    }

    /** The client's file name is kept only as a label: never used as a path. */
    private function safeName(?string $name): ?string
    {
        $clean = Str::of((string) $name)->basename()->replaceMatches('/[^\pL\pN._ -]+/u', '')->trim()->limit(200, '')->toString();

        return $clean === '' ? null : $clean;
    }
}
