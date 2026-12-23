<?php

namespace App\Enums;

/** Category of an in-app notification. Stored as a string column; validate with Rule::enum(). */
enum NotificationType: string
{
    case Info = 'info';
    case Pickup = 'pickup';
    case Reward = 'reward';
    case Complaint = 'complaint';
    case System = 'system';
    case Alert = 'alert';
    case Report = 'report';
    case Cleanup = 'cleanup';
    case Vehicle = 'vehicle';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
