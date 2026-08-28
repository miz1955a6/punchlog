<?php

// InvalidUser::$reason に対応する画面表示メッセージ (F-09)
return [
    'self_manager' => '自分自身を上長には設定できません。',
    'manager_role' => '上長には上長または管理者のみ指定できます。',
    'manager_cycle' => '上長の設定が循環しています。',
    'self_deactivation' => '自分自身を無効化することはできません。',
    'last_admin' => '管理者が最低1人必要です。',
    'has_subordinates' => '部下がいるため一般社員に変更できません。先に部下の上長を付け替えてください。',
];
