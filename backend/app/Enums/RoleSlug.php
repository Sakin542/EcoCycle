<?php

namespace App\Enums;

/**
 * The EcoCycle roles. Each role's level sets the hierarchy: a user may only
 * manage users and assign roles below their own highest level.
 */
enum RoleSlug: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case RecyclingCenterManager = 'recycling_center_manager';
    case CollectionAgent = 'collection_agent';
    case Resident = 'resident';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin',
            self::Admin => 'Admin',
            self::RecyclingCenterManager => 'Recycling Center Manager',
            self::CollectionAgent => 'Collection Agent',
            self::Resident => 'Resident',
        };
    }

    public function level(): int
    {
        return match ($this) {
            self::SuperAdmin => 100,
            self::Admin => 80,
            self::RecyclingCenterManager => 40,
            self::CollectionAgent => 30,
            self::Resident => 10,
        };
    }

    /** The only role public registration can grant. */
    public static function default(): self
    {
        return self::Resident;
    }
}
