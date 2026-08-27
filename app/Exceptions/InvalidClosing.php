<?php

namespace App\Exceptions;

use DomainException;

/**
 * 月次締めの制約違反 (state-machines.md 月次締め)。
 * reason は lang/ja/closing.php のキーに対応する。
 */
class InvalidClosing extends DomainException
{
    private function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function alreadyClosed(): self
    {
        return new self('already_closed', 'This month is already closed.');
    }

    public static function notClosed(): self
    {
        return new self('not_closed', 'This month is not closed.');
    }

    public static function pendingCorrections(): self
    {
        return new self('pending_corrections', 'Pending correction requests exist for this month.');
    }

    public static function incompleteSessions(): self
    {
        return new self('incomplete_sessions', 'Incomplete work sessions exist in this month.');
    }

    public static function previousMonthReopened(): self
    {
        return new self('previous_month_reopened', 'The previous month is reopened and its last week spills into this month; close the previous month first.');
    }

    public static function nextMonthClosed(): self
    {
        return new self('next_month_closed', 'The last week of this month spills into the next month, which is still closed; reopen the next month first.');
    }
}
