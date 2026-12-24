<?php

namespace App\Enums;

/** Where waste received by a center came from (STEP 17). */
enum RecyclingSource: string
{
    case Collection = 'collection';
    case Direct = 'direct';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Collection => 'EcoCycle pickup',
            self::Direct => 'Brought to the center',
            self::Other => 'Other source',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
