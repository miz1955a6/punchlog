<?php

// InvalidPunch::$reason に対応する画面表示メッセージ (F-01)
return [
    'still_working' => '勤務中のため出勤打刻できません(日跨ぎ勤務中の誤操作の可能性があります)。',
    'second_session_same_work_day' => '同じ勤務日に2回目の勤務は開始できません。修正申請で対応してください。',
    'already_finished_today' => '本日は退勤済みです。変更は修正申請から行ってください。',
    'not_working' => '出勤打刻がありません。先に出勤してください。',
    'not_on_break' => '休憩中ではないため、休憩終了は打刻できません。',
    'already_on_break' => 'すでに休憩中です。',
    'on_break' => '休憩中は退勤できません。先に休憩を終了してください。',
    'month_closed' => 'この勤務日の月は締め済みのため打刻できません。',
    'user_deactivated' => 'このアカウントは無効化されています。',
];
