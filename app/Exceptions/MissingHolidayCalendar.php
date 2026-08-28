<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 祝日カレンダー (config/attendance.php の holidays) が対象年に未登録。
 * 黙って「祝日なし」で集計すると年明けから誤警報が出るため例外にする。
 * 画面はこれを捕捉して該当セクションだけ縮退させる (F-10)。
 */
class MissingHolidayCalendar extends RuntimeException
{
    public function __construct(public readonly int $year)
    {
        parent::__construct("attendance.holidays.{$year} is not configured.");
    }
}
