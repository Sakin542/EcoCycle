<?php

namespace App\Enums;

/**
 * A smart bin alert (STEP 16). Limits come from config('ecocycle.smart_bins'): almost full
 * from `almost_full`, full from `full`, overflow while an overflow event is open.
 */
enum BinAlertType: string
{
    case AlmostFull = 'almost_full';
    case Full = 'full';
    case Overflow = 'overflow';
    case NoRecentUpdate = 'no_recent_update';
    case Damaged = 'damaged';

    public function label(): string
    {
        return match ($this) {
            self::AlmostFull => 'Almost full',
            self::Full => 'Full',
            self::Overflow => 'Overflow',
            self::NoRecentUpdate => 'No recent update',
            self::Damaged => 'Damaged',
        };
    }

    public function severity(): AlertSeverity
    {
        return match ($this) {
            self::AlmostFull => AlertSeverity::Info,
            self::Overflow => AlertSeverity::Critical,
            default => AlertSeverity::Warning,
        };
    }

    /** Almost full, full and overflow are "level" alerts: at most one of them per bin. */
    public function isLevel(): bool
    {
        return in_array($this, [self::AlmostFull, self::Full, self::Overflow], true);
    }

    /** Higher = worse (level alerts only). */
    public function rank(): int
    {
        return match ($this) {
            self::AlmostFull => 1,
            self::Full => 2,
            self::Overflow => 3,
            default => 0,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
