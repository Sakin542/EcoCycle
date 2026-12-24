<?php

namespace App\Support;

/**
 * CSV cells that spreadsheets cannot run as formulas: text starting with = + - @ or a tab /
 * carriage return gets a leading ' (OWASP "CSV injection"). Numbers are written as they are.
 */
final class SafeCsv
{
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /** @param list<mixed> $row @return list<string> */
    public static function row(array $row): array
    {
        return array_map([self::class, 'cell'], $row);
    }
}
