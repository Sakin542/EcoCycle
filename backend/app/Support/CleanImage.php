<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Re-encodes an uploaded photo with GD (STEP 15), the same way waste report photos are handled:
 * the real type is read from the bytes, the image must decode, EXIF (GPS position, device
 * details) and anything appended are dropped, phone rotation is kept and large photos are
 * scaled down. Returns the clean bytes and the file extension.
 */
final class CleanImage
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public const MAX_EDGE = 2048;

    /** @return array{0: string, 1: string} bytes, extension */
    public static function from(UploadedFile $file, string $field = 'photo', ?int $maxKb = null): array
    {
        $path = $file->getRealPath();
        if ($maxKb !== null && $file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages([$field => "The photo must be {$maxKb} KB or smaller."]);
        }
        $mime = $path ? ((new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '') : '';
        $bytes = isset(self::TYPES[$mime]) ? @file_get_contents($path) : false;
        $image = $bytes !== false ? @imagecreatefromstring($bytes) : false;
        if (! $image instanceof \GdImage) {
            throw ValidationException::withMessages([$field => 'The photo must be a JPG, PNG or WebP image.']);
        }

        $image = self::scaleDown(self::orient($image, $mime, $path));
        ob_start();
        match ($mime) {
            'image/png' => (function () use ($image) {
                imagesavealpha($image, true);
                imagepng($image, null, 6);
            })(),
            'image/webp' => imagewebp($image, null, 82),
            default => imagejpeg($image, null, 85),
        };
        $clean = (string) ob_get_clean();
        imagedestroy($image);

        return [$clean, self::TYPES[$mime]];
    }

    private static function orient(\GdImage $image, string $mime, string $path): \GdImage
    {
        if ($mime !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $image;
        }
        $rotated = match ((int) (@exif_read_data($path)['Orientation'] ?? 1)) {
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

    private static function scaleDown(\GdImage $image): \GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $longest = max($w, $h);
        if ($longest <= self::MAX_EDGE) {
            return $image;
        }
        $ratio = self::MAX_EDGE / $longest;
        $scaled = imagescale($image, max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio)));
        if ($scaled instanceof \GdImage) {
            imagedestroy($image);

            return $scaled;
        }

        return $image;
    }
}
