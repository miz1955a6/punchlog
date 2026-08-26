<?php

namespace App\Enums;

/**
 * 勤務セッションの状態 (state-machines.md 打刻順序)。
 */
enum WorkSessionState: string
{
    case NotStarted = 'not_started';
    case Working = 'working';
    case OnBreak = 'on_break';
    case Finished = 'finished';
}
