<?php

namespace App\Enums;

/** How a recycling submission reaches the center (STEP 18). */
enum SubmissionMethod: string
{
    case DropOff = 'drop_off';
    case Pickup = 'pickup';

    public function label(): string
    {
        return match ($this) {
            self::DropOff => 'I bring it to the center',
            self::Pickup => 'EcoCycle picks it up',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
