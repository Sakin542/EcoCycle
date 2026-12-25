<?php

namespace App\Services\Moderation;

use Normalizer;

/**
 * Cleans text before the automatic text check: Unicode NFKC (so look-alike letters and full-width
 * digits become normal ones), lower case, invisible characters removed, Bangla digits read as
 * normal digits, spaces tidied, and long runs of one letter reduced ("fuuuuck" -> "fuck").
 */
final class TextNormalizer
{
    private const BANGLA_DIGITS = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    /** NFKC, lower case, no invisible characters, Bangla digits as digits, tidy spaces. */
    public static function clean(string $text): string
    {
        $t = class_exists(Normalizer::class) ? (Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text) : $text;
        $t = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{FEFF}\x{00AD}]/u', '', $t) ?? $t;
        $t = strtr($t, self::BANGLA_DIGITS);
        $t = mb_strtolower($t, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    /** clean() plus every run of a repeated letter reduced to one letter: for word matching. */
    public static function squeeze(string $text): string
    {
        return preg_replace('/(\p{L})\1+/u', '$1', self::clean($text)) ?? $text;
    }

    /** Digits only, for phone numbers written with spaces, dashes or dots. */
    public static function digits(string $text): string
    {
        return preg_replace('/\D+/', '', strtr($text, self::BANGLA_DIGITS)) ?? '';
    }
}
