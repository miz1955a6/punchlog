<?php

namespace App\Exceptions;

use DomainException;

/**
 * 打刻順序の制約違反 (state-machines.md)。
 * $code は UI 層でのメッセージ変換キー (lang/ja/punch.php)。
 */
class InvalidPunch extends DomainException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function stillWorking(): self
    {
        return new self('still_working', 'An open work session exists; clock-in within the re-clock-in window is treated as a mispunch.');
    }

    public static function secondSessionSameWorkDay(): self
    {
        return new self('second_session_same_work_day', 'A second work session on the same work date is not allowed; resolve via correction request.');
    }

    public static function alreadyFinishedToday(): self
    {
        return new self('already_finished_today', 'Work for this date is already finished; changes require a correction request.');
    }

    public static function notWorking(): self
    {
        return new self('not_working', 'No open work session; clock in first.');
    }

    public static function notOnBreak(): self
    {
        return new self('not_on_break', 'Cannot end a break while not on break.');
    }

    public static function alreadyOnBreak(): self
    {
        return new self('already_on_break', 'Already on break.');
    }

    public static function onBreak(): self
    {
        return new self('on_break', 'Cannot clock out while on break; end the break first.');
    }

    public static function monthClosed(): self
    {
        return new self('month_closed', 'The month for this work date is closed.');
    }

    public static function userDeactivated(): self
    {
        return new self('user_deactivated', 'Deactivated users cannot punch.');
    }
}
