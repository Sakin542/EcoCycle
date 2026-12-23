<?php

namespace App\Enums;

/**
 * A collection route (STEP 13): draft → assigned → in_progress → completed, or cancelled.
 * Stored as a string column; changes only through CollectionRouteService / CollectorRouteService.
 */
enum RouteStatus: string
{
    case Draft = 'draft';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Assigned => 'Assigned',
            self::InProgress => 'In progress',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** Its stops hold their pickups: a pickup may be on one active route only. */
    public function isActive(): bool
    {
        return in_array($this, [self::Draft, self::Assigned, self::InProgress], true);
    }

    /** Staff may still add, remove and reorder any stop. */
    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::Assigned], true);
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return [self::Draft->value, self::Assigned->value, self::InProgress->value];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
