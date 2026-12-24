<?php

namespace App\Enums;

/**
 * How full a bin is (STEP 14), worked out from its level and open overflow event; separate
 * from its status. Limits: ecocycle.smart_bins.almost_full / full / overflowing.
 * normal < almost_full (80) < full (95) < overflowing (100, or reported by a person).
 */
enum BinCondition: string
{
    case Normal = 'normal';
    case AlmostFull = 'almost_full';
    case Full = 'full';
    case Overflowing = 'overflowing';

    public static function fromLevel(?int $level, bool $openOverflow = false): self
    {
        $c = config('ecocycle.smart_bins');

        return match (true) {
            $openOverflow || ($level !== null && $level >= $c['overflowing']) => self::Overflowing,
            $level !== null && $level >= $c['full'] => self::Full,
            $level !== null && $level >= $c['almost_full'] => self::AlmostFull,
            default => self::Normal,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::AlmostFull => 'Almost full',
            self::Full => 'Full',
            self::Overflowing => 'Overflowing',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
