<?php

namespace App\Support;

use App\Models\Closing;

/**
 * 書き込み経路の締め判定 (state-machines.md)。
 * 「共有ロック取得 → 締め確認」の不変条件を1箇所に保つ。
 * 判定だけが必要な読み取り経路は Closing::isMonthClosed を直接使ってよい。
 */
class MonthGuard
{
    /**
     * 対象月への書き込みを直列化した上で、締め済みかを返す。
     * 呼び出し元のトランザクション内で使うこと (ロックは commit まで保持)。
     */
    public static function closedForWrite(string $yearMonth): bool
    {
        MonthLock::acquireShared($yearMonth);

        return Closing::isMonthClosed($yearMonth);
    }
}
