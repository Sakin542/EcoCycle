<?php

namespace App\Support;

/**
 * STEP 20: a 64-bit difference hash (dHash) of a photo, to notice the same photo used again in
 * another person's post (resized or re-saved copies give a hash a few bits apart). It does not
 * understand what the photo shows.
 */
final class ImageHash
{
    /** 16 hex characters, or null when the image cannot be read. */
    public static function dhash(string $bytes): ?string
    {
        $img = @imagecreatefromstring($bytes);
        if (! $img instanceof \GdImage) {
            return null;
        }
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $img, 0, 0, 0, 0, 9, 8, imagesx($img), imagesy($img));
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= self::grey($small, $x, $y) > self::grey($small, $x + 1, $y) ? '1' : '0';
            }
        }
        imagedestroy($small);
        imagedestroy($img);

        return str_pad(base_convert(substr($bits, 0, 32), 2, 16), 8, '0', STR_PAD_LEFT).str_pad(base_convert(substr($bits, 32), 2, 16), 8, '0', STR_PAD_LEFT);
    }

    /** Number of different bits between two hashes (0 = the same picture). */
    public static function distance(string $a, string $b): int
    {
        $d = 0;
        for ($i = 0; $i < 16; $i += 8) {
            $d += substr_count(decbin(hexdec(substr($a, $i, 8)) ^ hexdec(substr($b, $i, 8))), '1');
        }

        return $d;
    }

    private static function grey(\GdImage $img, int $x, int $y): float
    {
        $c = imagecolorat($img, $x, $y);

        return 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255);
    }
}
