<?php

namespace App\Enums;

/** Whether a waste category breaks down naturally. */
enum Biodegradability: string
{
    case Yes = 'yes';
    case Depends = 'depends';
    case No = 'no';

    public function label(): string
    {
        return match ($this) {
            self::Yes => 'Biodegradable',
            self::Depends => 'Depends on the material',
            self::No => 'Not biodegradable',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
