<?php

namespace App\Enums;

/** What kind of place an address is; shown as the address label in the UI. */
enum AddressType: string
{
    case Home = 'home';
    case Office = 'office';
    case School = 'school';
    case Business = 'business';
    case Other = 'other';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
