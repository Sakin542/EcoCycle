<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Re-encodes an uploaded photo with GD (STEP 15), the same way waste report photos are handled:
 * the real type is read from the bytes, the image must decode, EXIF (GPS position, device
 * details) and anything appended are dropped, phone rotation is kept and large photos are
 * scaled down. Returns the clean bytes and the file extension.
 *
 * The colour profile (ICC) is kept: phones shoot in Display P3, and GD drops the profile, which
 * made photos look faded (washed-out colours). Only the profile is copied, never EXIF or GPS.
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
            default => imagejpeg($image, null, 92),
        };
        $clean = self::withProfile((string) ob_get_clean(), $bytes, $mime);
        imagedestroy($image);

        return [$clean, self::TYPES[$mime]];
    }

    /** Copies the original's ICC colour profile (and nothing else) into the re-encoded image. */
    private static function withProfile(string $clean, string $original, string $mime): string
    {
        if ($mime === 'image/jpeg') {
            $segments = '';
            $pos = 2; // after SOI
            $len = strlen($original);
            while ($pos + 4 <= $len && $original[$pos] === "\xFF") {
                $marker = ord($original[$pos + 1]);
                if ($marker === 0xDA || $marker === 0xD9) {
                    break; // image data starts: no more headers
                }
                $size = unpack('n', substr($original, $pos + 2, 2))[1];
                if ($marker === 0xE2 && substr($original, $pos + 4, 12) === "ICC_PROFILE\0") {
                    $segments .= substr($original, $pos, $size + 2);
                }
                $pos += $size + 2;
            }

            return $segments !== '' && str_starts_with($clean, "\xFF\xD8") ? "\xFF\xD8".$segments.substr($clean, 2) : $clean;
        }
        if ($mime === 'image/png' && ($at = strpos($original, 'iCCP')) !== false && $at >= 4) {
            $chunk = substr($original, $at - 4, unpack('N', substr($original, $at - 4, 4))[1] + 12);
            $ihdrEnd = 8 + 8 + 13 + 4; // signature + IHDR chunk

            return substr($clean, 0, $ihdrEnd).$chunk.substr($clean, $ihdrEnd);
        }

        return $clean;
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
