<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * BDT amounts as decimal strings with two decimals, worked out with bcmath (STEP 19). Never a
 * float. bcmath cuts extra decimals instead of rounding, so every product goes through
 * roundHalfUp(): 1.33 kg x 7.75 = 10.3075 -> 10.31; 0.125 -> 0.13; -0.125 -> -0.13.
 */
final class Money
{
    public const SCALE = 2;

    /** A strict decimal string ("12", "12.5", "12.50"): at most `$decimals` decimals, no sign unless allowed. */
    public static function parse(mixed $value, int $decimals = 2, bool $allowNegative = false, int $maxDigits = 10): string
    {
        if (is_float($value)) {
            throw new InvalidArgumentException('Amounts must be decimal strings, never floats.');
        }
        $value = trim((string) $value);
        $sign = $allowNegative ? '-?' : '';
        if (! preg_match('/^'.$sign.'\d{1,'.$maxDigits.'}(\.\d{1,'.$decimals.'})?$/', $value)) {
            throw new InvalidArgumentException("Not a valid amount: {$value}");
        }

        return bcadd($value, '0', $decimals);
    }

    /** Rounds half away from zero to `$scale` decimals. */
    public static function roundHalfUp(string $value, int $scale = self::SCALE): string
    {
        $half = '0.'.str_repeat('0', $scale).'5';
        $shifted = self::isNegative($value) ? bcsub($value, $half, $scale + 1) : bcadd($value, $half, $scale + 1);

        return bcadd($shifted, '0', $scale); // bcadd at a lower scale cuts the rest
    }

    /** kg x price per kg, rounded half up to 2 decimals. */
    public static function lineValue(string $kg, string $pricePerKg): string
    {
        return self::roundHalfUp(bcmul($kg, $pricePerKg, 8));
    }

    public static function add(string ...$values): string
    {
        return array_reduce($values, fn (string $sum, string $v) => bcadd($sum, $v, self::SCALE), '0.00');
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub($a, $b, self::SCALE);
    }

    public static function cmp(string $a, string $b): int
    {
        return bccomp($a, $b, self::SCALE);
    }

    public static function isZero(string $value): bool
    {
        return bccomp($value, '0', 4) === 0;
    }

    public static function isNegative(string $value): bool
    {
        return bccomp($value, '0', 8) < 0;
    }

    public static function abs(string $value): string
    {
        return self::isNegative($value) ? bcmul($value, '-1', self::SCALE) : bcadd($value, '0', self::SCALE);
    }

    /** How far `$new` is from `$old`, in whole percent (rounded half up); null when there is no old price. */
    public static function changePercent(?string $old, string $new): ?string
    {
        if ($old === null || self::isZero($old)) {
            return null;
        }

        return self::roundHalfUp(bcmul(bcdiv(bcsub($new, $old, 8), $old, 8), '100', 8), 0);
    }
}
