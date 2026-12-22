<?php

namespace App\Enums;

/** Lifecycle of an organisation-like record: recycling centres, organisations, waste banks. Stored as a string column; validate with Rule::enum(). */
enum RecordStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Suspended = 'suspended';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
