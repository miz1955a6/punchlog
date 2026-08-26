<?php

namespace App\Exceptions;

use DomainException;

/**
 * 打刻順序の制約違反 (state-machines.md)。UI 層でメッセージに変換する。
 */
class InvalidPunch extends DomainException
{
    public static function stillWorking(): self
    {
        return new self('An open work session exists; clock-in within the re-clock-in window is treated as a mispunch.');
    }

    public static function secondSessionSameWorkDay(): self
    {
        return new self('A second work session on the same work date is not allowed; resolve via correction request.');
    }

    public static function alreadyFinishedToday(): self
    {
        return new self('Work for this date is already finished; changes require a correction request.');
    }

    public static function notWorking(): self
    {
        return new self('No open work session; clock in first.');
    }

    public static function notOnBreak(): self
    {
        return new self('Cannot end a break while not on break.');
    }

    public static function alreadyOnBreak(): self
    {
        return new self('Already on break.');
    }

    public static function onBreak(): self
    {
        return new self('Cannot clock out while on break; end the break first.');
    }

    public static function monthClosed(): self
    {
        return new self('The month for this work date is closed.');
    }

    public static function userDeactivated(): self
    {
        return new self('Deactivated users cannot punch.');
    }
}
