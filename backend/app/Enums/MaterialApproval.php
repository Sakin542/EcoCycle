<?php

namespace App\Enums;

/** Hazardous waste, e-waste and medical waste need an admin before they show as accepted (STEP 17). */
enum MaterialApproval: string
{
    case Approved = 'approved';
    case Pending = 'pending';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Approved => 'Approved',
            self::Pending => 'Waiting for admin approval',
            self::Rejected => 'Not approved',
        };
    }
}
