<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * year_month 単位の直列化 (er-diagram.md / state-machines.md)。
 * 締め・承認・打刻・申請作成が同一トランザクション内でこのロックを取ることで
 * 「締め済み月に打刻が入る」競合を防ぐ。PostgreSQL のアドバイザリロックを
 * 使用し、トランザクション終了で自動解放される。SQLite は単一ライターのため
 * 追加ロック不要(no-op)。
 */
class MonthLock
{
    public static function acquire(string $yearMonth): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$yearMonth]);
        }
    }
}
