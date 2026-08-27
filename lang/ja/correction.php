<?php

// InvalidCorrection::$reason に対応する画面表示メッセージ (F-03/F-04)
return [
    'month_closed' => 'この勤務日の月は締め済みのため申請できません。',
    'pending_exists' => 'この勤務日には承認待ちの申請がすでにあります。',
    'invalid_sequence' => '修正後の打刻列が正しい順序ではありません(出勤→休憩→退勤の順序を確認してください)。',
    'future_time' => '未来の時刻は指定できません。',
    'work_date_mismatch' => '修正後の出勤時刻が対象勤務日に属していません。',
    'stale_before' => '申請後に打刻が変更されています。内容を確認して再申請してください。',
    'already_reviewed' => 'この申請はすでに処理されています。',
    'adjacent_overlap' => '前後の勤務日の打刻と時間が重なっています。',
    'no_change' => '現在の打刻と同じ内容です。変更箇所がありません。',
];
