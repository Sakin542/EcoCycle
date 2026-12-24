<?php

namespace App\Enums;

/**
 * Quality grade of a submitted material (STEP 18). Always decided by the person at the center;
 * an AI suggestion (Part B) is only ever A, B or C and never saved as the grade.
 */
enum MaterialGrade: string
{
    case A = 'A';
    case B = 'B';
    case C = 'C';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::A => 'Grade A: clean, dry and sorted',
            self::B => 'Grade B: a little dirt or mixing',
            self::C => 'Grade C: needs cleaning or sorting',
            self::Rejected => 'Rejected: cannot be recycled',
        };
    }

    public function short(): string
    {
        return $this === self::Rejected ? 'Rejected' : "Grade {$this->value}";
    }

    public function icon(): string
    {
        return match ($this) {
            self::A => '★',
            self::B => '◆',
            self::C => '▲',
            self::Rejected => '✕',
        };
    }

    /** C and rejected need a reason. */
    public function needsReason(): bool
    {
        return in_array($this, [self::C, self::Rejected], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** The grades a model may suggest (never "rejected"). @return list<string> */
    public static function suggestable(): array
    {
        return ['A', 'B', 'C'];
    }
}
