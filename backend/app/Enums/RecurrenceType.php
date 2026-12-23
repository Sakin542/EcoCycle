<?php

namespace App\Enums;

/** How often a recurring pickup repeats (STEP 10). `custom` repeats every recurrence_interval days. */
enum RecurrenceType: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Biweekly = 'biweekly';
    case Monthly = 'monthly';
    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::Daily => 'Every day',
            self::Weekly => 'Every week',
            self::Biweekly => 'Every two weeks',
            self::Monthly => 'Every month',
            self::Custom => 'Custom',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
