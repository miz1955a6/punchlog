<?php

namespace App\Support;

use App\Domain\Attendance\WorkDate;
use Illuminate\Support\Carbon;

/**
 * 'Y-m' 形式の月パラメータの検証と現在月の導出 (ADR-0005: WorkDate 経由)。
 * コントローラ間で正規表現とフォールバックの実装が割れないように一元化する。
 */
class YearMonth
{
    public const PATTERN = '/^\d{4}-(0[1-9]|1[0-2])\z/';

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }

    public static function current(): string
    {
        return substr(WorkDate::of(Carbon::now()), 0, 7);
    }
}
