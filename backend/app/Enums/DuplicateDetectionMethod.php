<?php

namespace App\Enums;

/** Which signal suggested that two reports may describe the same problem. */
enum DuplicateDetectionMethod: string
{
    case Location = 'location';
    case Text = 'text';
    case LocationText = 'location_text';
    /** Reserved for a future perceptual-hash or embedding comparison (see ImageSimilarity). */
    case Image = 'image';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Location => 'Nearby location',
            self::Text => 'Similar description',
            self::LocationText => 'Nearby and similar description',
            self::Image => 'Similar photos',
            self::Manual => 'Linked by staff',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
