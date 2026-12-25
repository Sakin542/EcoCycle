<?php

namespace App\Enums;

/** STEP 20: a marketplace listing (sell offer or buyer request). Stored as a string column. */
enum ListingStatus: string
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case Active = 'active';
    case Paused = 'paused';
    case SoldOut = 'sold_out';
    case Expired = 'expired';
    case Removed = 'removed';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::InReview => 'Being checked',
            self::Active => 'Active',
            self::Paused => 'Paused',
            self::SoldOut => 'Sold out',
            self::Expired => 'Expired',
            self::Removed => 'Removed',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Draft => '✎',
            self::InReview => '⏳',
            self::Active => '✓',
            self::Paused => '⏸',
            self::SoldOut => '★',
            self::Expired => '⌛',
            self::Removed => '✕',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
