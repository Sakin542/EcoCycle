<?php

namespace App\Enums;

enum VehicleDocumentType: string
{
    case Registration = 'registration';
    case Insurance = 'insurance';
    case Fitness = 'fitness';
    case TaxToken = 'tax_token';

    public function label(): string
    {
        return match ($this) {
            self::Registration => 'Registration',
            self::Insurance => 'Insurance',
            self::Fitness => 'Fitness certificate',
            self::TaxToken => 'Tax token',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
