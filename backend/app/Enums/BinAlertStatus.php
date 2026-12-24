<?php

namespace App\Enums;

/** STEP 16: open → acknowledged (someone has seen it) → resolved (automatically or by hand). */
enum BinAlertStatus: string
{
    case Open = 'open';
    case Acknowledged = 'acknowledged';
    case Resolved = 'resolved';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function isUnresolved(): bool
    {
        return $this !== self::Resolved;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
