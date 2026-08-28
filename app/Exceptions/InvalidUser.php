<?php

namespace App\Exceptions;

use DomainException;

/**
 * ユーザー管理 (F-09) の制約違反。reason は lang/ja/user.php のキー。
 */
class InvalidUser extends DomainException
{
    private function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function selfManager(): self
    {
        return new self('self_manager', 'A user cannot be their own manager.');
    }

    public static function managerRole(): self
    {
        return new self('manager_role', 'A manager must have the manager or admin role.');
    }

    public static function managerCycle(): self
    {
        return new self('manager_cycle', 'Manager assignment would create a cycle.');
    }

    public static function selfDeactivation(): self
    {
        return new self('self_deactivation', 'An administrator cannot deactivate themselves.');
    }

    public static function lastAdmin(): self
    {
        return new self('last_admin', 'The last active administrator must remain.');
    }

    public static function hasSubordinates(): self
    {
        return new self('has_subordinates', 'A user with subordinates cannot lose the manager role.');
    }
}
