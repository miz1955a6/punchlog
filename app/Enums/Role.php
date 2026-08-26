<?php

namespace App\Enums;

enum Role: string
{
    case Employee = 'employee';
    case Manager = 'manager';
    case Admin = 'admin';

    /**
     * Roles that may be assigned as another user's manager.
     *
     * @return array<int, self>
     */
    public static function managerCapable(): array
    {
        return [self::Manager, self::Admin];
    }
}
