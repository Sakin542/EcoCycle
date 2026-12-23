<?php

namespace App\Enums;

/** How a waste category can be recycled. */
enum Recyclability: string
{
    case Yes = 'yes';
    case Conditional = 'conditional';
    case Specialized = 'specialized';
    case No = 'no';

    public function label(): string
    {
        return match ($this) {
            self::Yes => 'Recyclable',
            self::Conditional => 'Depends on type or condition',
            self::Specialized => 'Specialised processing only',
            self::No => 'Not recyclable',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
