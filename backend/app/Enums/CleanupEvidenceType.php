<?php

namespace App\Enums;

/** Whether a cleanup photo documents the site before or after the work. */
enum CleanupEvidenceType: string
{
    case Before = 'before';
    case After = 'after';

    public function label(): string
    {
        return match ($this) {
            self::Before => 'Before cleanup',
            self::After => 'After cleanup',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
