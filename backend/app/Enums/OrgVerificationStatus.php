<?php

namespace App\Enums;

/** STEP 20: a recycler or NGO verification. Stored as a string column. */
enum OrgVerificationStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for a check',
            self::Approved => 'Verified',
            self::Rejected => 'Not approved',
            self::Expired => 'Expired',
            self::Revoked => 'Withdrawn',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Pending => '⏳',
            self::Approved => '✓',
            self::Rejected => '✕',
            self::Expired => '⌛',
            self::Revoked => '⊘',
        };
    }
}
