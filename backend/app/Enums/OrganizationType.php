<?php

namespace App\Enums;

/** Kinds of partner organisations. Stored as a string column; validate with Rule::enum(). */
enum OrganizationType: string
{
    case Ngo = 'ngo';
    case Business = 'business';
    case Government = 'government';
    case School = 'school';
    case Community = 'community';
    case Recycler = 'recycler';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
