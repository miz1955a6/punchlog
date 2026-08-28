<?php

namespace App\Exceptions;

use DomainException;

/**
 * アサイン登録の制約違反 (F-11)。reason は lang/ja/assignment.php のキー。
 */
class InvalidAssignment extends DomainException
{
    private function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function periodInverted(): self
    {
        return new self('period_inverted', 'Assignment period is inverted.');
    }

    public static function overlap(): self
    {
        return new self('overlap', 'Assignment period overlaps an existing assignment.');
    }

    public static function settlementRangeInverted(): self
    {
        return new self('settlement_range_inverted', 'Settlement minimum exceeds maximum.');
    }
}
