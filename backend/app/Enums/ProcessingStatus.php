<?php

namespace App\Enums;

/**
 * Progress of waste at a recycling centre. Stored as a string column; validate with Rule::enum().
 * STEP 17: only the next steps below are allowed; completed and rejected are final (after that
 * only an admin corrects a record, with a reason).
 */
enum ProcessingStatus: string
{
    case Received = 'received';
    case Sorting = 'sorting';
    case Processing = 'processing';
    case Completed = 'completed';
    case Rejected = 'rejected';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** @return list<self> */
    public function nextSteps(): array
    {
        return match ($this) {
            self::Received => [self::Sorting, self::Rejected],
            self::Sorting => [self::Processing, self::Rejected],
            self::Processing => [self::Completed, self::Rejected],
            default => [],
        };
    }

    public function canMoveTo(self $next): bool
    {
        return in_array($next, $this->nextSteps(), true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Completed, self::Rejected], true);
    }

    /** Still at the center, not processed yet (counts as storage use). @return list<string> */
    public static function inStorageValues(): array
    {
        return [self::Received->value, self::Sorting->value, self::Processing->value];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
