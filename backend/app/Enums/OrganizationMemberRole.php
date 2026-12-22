<?php

namespace App\Enums;

/** A user role inside an organisation (organization_users). Stored as a string column; validate with Rule::enum(). */
enum OrganizationMemberRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Member = 'member';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
