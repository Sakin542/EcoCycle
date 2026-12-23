<?php

namespace App\Enums;

/** A reviewer's judgement of the photos and details a reporter supplied (STEP 09). */
enum EvidenceAssessment: string
{
    case Sufficient = 'sufficient';
    case Insufficient = 'insufficient';

    public function label(): string
    {
        return match ($this) {
            self::Sufficient => 'Evidence sufficient',
            self::Insufficient => 'Evidence insufficient',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
