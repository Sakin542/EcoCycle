<?php

namespace App\Enums;

enum BinMaintenanceType: string
{
    case Cleaning = 'cleaning';
    case Repair = 'repair';
    case Relocation = 'relocation';
    case Replacement = 'replacement';
    case Inspection = 'inspection';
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
