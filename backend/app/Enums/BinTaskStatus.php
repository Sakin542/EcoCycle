<?php

namespace App\Enums;

/**
 * A bin collection task (STEP 16). pending (waiting for staff approval) → approved → planned
 * (a collector, or a route) → in_progress → completed; or failed (staff plan it again) or
 * cancelled. Every status except completed and cancelled is "active" (one per bin).
 */
enum BinTaskStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Planned = 'planned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for approval',
            self::Approved => 'Approved',
            self::Planned => 'Planned',
            self::InProgress => 'In progress',
            self::Completed => 'Completed',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isActive(): bool
    {
        return ! in_array($this, [self::Completed, self::Cancelled], true);
    }

    /** Not started yet (can be cancelled when the bin is emptied, or planned again). */
    public function notStarted(): bool
    {
        return in_array($this, [self::Pending, self::Approved, self::Planned, self::Failed], true);
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => $s->isActive())));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
