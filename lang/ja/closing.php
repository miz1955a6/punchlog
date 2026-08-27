<?php

// InvalidClosing::$reason に対応する画面表示メッセージ (F-06)
return [
    'already_closed' => 'この月はすでに締め済みです。',
    'not_closed' => 'この月は締められていません。',
    'pending_corrections' => '承認待ちの修正申請が残っているため締められません。先に承認または差戻しを行ってください。',
    'incomplete_sessions' => '退勤打刻のない勤務が残っているため締められません。修正申請で解消してください。',
    'next_month_closed' => 'この月の最終週が翌月に食い込んでおり、翌月が締め済みです。先に翌月の締めを解除してください。',
];
