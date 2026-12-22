<?php

namespace App\Enums;

/** Identity/document verification of a collector. Stored as a string column; validate with Rule::enum(). */
enum VerificationStatus: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
