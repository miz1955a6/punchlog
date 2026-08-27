<?php

namespace App\Exceptions;

use DomainException;

/**
 * 修正申請の制約違反 (state-machines.md 承認時の反映仕様)。
 * reason は lang/ja/correction.php のキーに対応する。
 */
class InvalidCorrection extends DomainException
{
    private function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function monthClosed(): self
    {
        return new self('month_closed', 'The month for this work date is closed.');
    }

    public static function pendingExists(): self
    {
        return new self('pending_exists', 'A pending correction request already exists for this work date.');
    }

    public static function invalidSequence(): self
    {
        return new self('invalid_sequence', 'The corrected punches do not form a valid punch sequence.');
    }

    public static function futureTime(): self
    {
        return new self('future_time', 'Corrected punches must not be in the future.');
    }

    public static function workDateMismatch(): self
    {
        return new self('work_date_mismatch', 'The corrected punches do not belong to the requested work date.');
    }

    public static function staleBefore(): self
    {
        return new self('stale_before', 'The punches have changed since this request was submitted; ask for a re-submission.');
    }

    public static function alreadyReviewed(): self
    {
        return new self('already_reviewed', 'This correction request has already been reviewed.');
    }

    public static function overlapsAdjacentDay(): self
    {
        return new self('adjacent_overlap', 'The corrected punches overlap punches on an adjacent work date.');
    }

    public static function noChange(): self
    {
        return new self('no_change', 'The corrected punches are identical to the current punches.');
    }
}
