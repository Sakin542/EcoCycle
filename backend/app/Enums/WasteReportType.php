<?php

namespace App\Enums;

/** What kind of waste problem a report describes. */
enum WasteReportType: string
{
    case General = 'general';
    case IllegalDumping = 'illegal_dumping';
    case Overflowing = 'overflowing';
    case Roadside = 'roadside';
    case PublicArea = 'public_area';
    case Uncollected = 'uncollected';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::General => 'General waste report',
            self::IllegalDumping => 'Illegal dumping',
            self::Overflowing => 'Overflowing waste',
            self::Roadside => 'Roadside waste',
            self::PublicArea => 'Public area waste',
            self::Uncollected => 'Uncollected waste',
            self::Other => 'Other waste issue',
        };
    }

    /** The category is optional where the waste may be mixed or unknown. */
    public function requiresCategory(): bool
    {
        return ! in_array($this, [self::IllegalDumping, self::Other], true);
    }

    /** Illegal dumping needs photo evidence. */
    public function requiresImage(): bool
    {
        return $this === self::IllegalDumping;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
