<?php

namespace App\Enums;

/** Where an address is used. Stored as a string column; validate with Rule::enum(). */
enum AddressType: string
{
    case Home = 'home';
    case Work = 'work';
    case Business = 'business';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
