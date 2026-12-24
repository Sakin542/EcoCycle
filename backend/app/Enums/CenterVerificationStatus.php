<?php

namespace App\Enums;

/** STEP 17: a center applied for by a manager stays hidden until an admin verifies it. */
enum CenterVerificationStatus: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for verification',
            self::Verified => 'Verified',
            self::Rejected => 'Rejected',
        };
    }
}
