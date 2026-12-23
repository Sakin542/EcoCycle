<?php

namespace App\Enums;

/**
 * Icons the React app can draw for a waste category (frontend/src/components/waste/CategoryIcon.jsx).
 * Admins pick one of these; anything else is rejected, so no category shows a blank icon.
 */
enum CategoryIcon: string
{
    case Leaf = 'leaf';
    case Bottle = 'bottle';
    case Newspaper = 'newspaper';
    case GlassWater = 'glass-water';
    case Can = 'can';
    case Cpu = 'cpu';
    case TriangleAlert = 'triangle-alert';
    case Brick = 'brick';
    case Trash = 'trash';
    case Shirt = 'shirt';
    case Recycle = 'recycle';
    case Package = 'package';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
