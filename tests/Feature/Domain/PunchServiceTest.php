<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-01
 */

use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Enums\WorkSessionState;
use App\Exceptions\InvalidPunch;
use App\Models\AuditLog;
use App\Models\Closing;
use App\Models\Punch;
use App\Models\User;
use Illuminate\Support\Carbon;

test('出勤→休憩→休憩戻り→退勤の正常サイクルが記録される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn, WorkLocation::Client);

    Carbon::setTestNow(jst('2026-08-25 12:00'));
    punchService()->punch($user, PunchType::BreakStart);

    Carbon::setTestNow(jst('2026-08-25 13:00'));
    punchService()->punch($user, PunchType::BreakEnd);

    Carbon::setTestNow(jst('2026-08-25 18:15'));
    punchService()->punch($user, PunchType::ClockOut);

    $punches = Punch::query()->orderBy('punched_at')->get();

    expect($punches)->toHaveCount(4)
        ->and($punches->pluck('type')->all())->toBe([
            PunchType::ClockIn, PunchType::BreakStart, PunchType::BreakEnd, PunchType::ClockOut,
        ])
        // 全打刻が同一勤務日に帰属し、勤務場所は出勤打刻から継承される
        ->and($punches->pluck('work_date')->map->toDateString()->unique()->all())->toBe(['2026-08-25'])
        ->and($punches->pluck('work_location')->unique()->all())->toBe([WorkLocation::Client])
        ->and(AuditLog::query()->where('action', 'punch.created')->count())->toBe(4)
        // 当日中は 退勤済 (打刻不可・修正申請のみを UI に示す)
        ->and(punchService()->currentState($user))->toBe(WorkSessionState::Finished);
});

test('退勤済の翌日は未出勤に戻る', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 18:00'));
    punchService()->punch($user, PunchType::ClockOut);

    expect(punchService()->currentState($user))->toBe(WorkSessionState::Finished);

    Carbon::setTestNow(jst('2026-08-26 08:00'));
    expect(punchService()->currentState($user))->toBe(WorkSessionState::NotStarted);
});

test('日跨ぎ勤務を朝退勤した直後の状態は退勤済(勤務日は前日でも当日打刻)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 22:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-26 07:00'));
    punchService()->punch($user, PunchType::ClockOut);

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    expect(punchService()->currentState($user))->toBe(WorkSessionState::Finished);

    // 翌日には未出勤に戻る
    Carbon::setTestNow(jst('2026-08-27 09:00'));
    expect(punchService()->currentState($user))->toBe(WorkSessionState::NotStarted);
});

test('無効化されたユーザーは打刻できない', function () {
    $user = User::factory()->deactivated()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'Deactivated');

test('修正由来の過去勤務日の打刻が現在のセッションを覆い隠さない', function () {
    $user = User::factory()->create();

    // 8/25 の退勤漏れ → 8/26 09:00 に新セッション開始
    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-26 09:00'));
    punchService()->punch($user, PunchType::ClockIn);

    // 修正申請の承認により 8/25 セッションの退勤 (punched_at 8/26 10:00) が反映された想定
    Punch::factory()->for($user)->type(PunchType::ClockOut)
        ->at(jst('2026-08-26 10:00')->utc())
        ->create(['work_date' => '2026-08-25', 'source' => 'correction']);

    // punched_at では修正打刻が最新だが、状態は 8/26 の勤務中セッションから導出される
    Carbon::setTestNow(jst('2026-08-26 12:00'));
    expect(punchService()->currentState($user))->toBe(WorkSessionState::Working);
    $punch = punchService()->punch($user, PunchType::BreakStart);

    expect($punch->work_date->toDateString())->toBe('2026-08-26');
});

test('currentState は打刻列から導出される', function () {
    $user = User::factory()->create();

    expect(punchService()->currentState($user))->toBe(WorkSessionState::NotStarted);

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    expect(punchService()->currentState($user))->toBe(WorkSessionState::Working);

    Carbon::setTestNow(jst('2026-08-25 12:00'));
    punchService()->punch($user, PunchType::BreakStart);
    expect(punchService()->currentState($user))->toBe(WorkSessionState::OnBreak);

    Carbon::setTestNow(jst('2026-08-25 13:00'));
    punchService()->punch($user, PunchType::BreakEnd);
    expect(punchService()->currentState($user))->toBe(WorkSessionState::Working);
});

test('未出勤では休憩開始できない', function () {
    $user = User::factory()->create();

    punchService()->punch($user, PunchType::BreakStart);
})->throws(InvalidPunch::class, 'No open work session');

test('未出勤では退勤できない', function () {
    $user = User::factory()->create();

    punchService()->punch($user, PunchType::ClockOut);
})->throws(InvalidPunch::class, 'No open work session');

test('勤務中の再出勤(閾値内)は誤打刻として拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);

    Carbon::setTestNow(jst('2026-08-25 16:59'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'mispunch');

test('勤務中(休憩外)の休憩終了は拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    punchService()->punch($user, PunchType::BreakEnd);
})->throws(InvalidPunch::class, 'not on break');

test('休憩中の休憩開始は拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 12:00'));
    punchService()->punch($user, PunchType::BreakStart);
    punchService()->punch($user, PunchType::BreakStart);
})->throws(InvalidPunch::class, 'Already on break');

test('休憩中の退勤は拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 12:00'));
    punchService()->punch($user, PunchType::BreakStart);
    punchService()->punch($user, PunchType::ClockOut);
})->throws(InvalidPunch::class, 'end the break first');

test('退勤済の当日に再出勤はできない(修正申請に誘導)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 18:00'));
    punchService()->punch($user, PunchType::ClockOut);

    Carbon::setTestNow(jst('2026-08-25 19:00'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'already finished');

test('退勤済の後に休憩打刻はできない', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 18:00'));
    punchService()->punch($user, PunchType::ClockOut);
    punchService()->punch($user, PunchType::BreakStart);
})->throws(InvalidPunch::class, 'No open work session');

test('日跨ぎ勤務は全打刻が出勤日の勤務日に帰属する', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 22:00'));
    punchService()->punch($user, PunchType::ClockIn);

    Carbon::setTestNow(jst('2026-08-26 01:00'));
    punchService()->punch($user, PunchType::BreakStart);

    Carbon::setTestNow(jst('2026-08-26 01:30'));
    punchService()->punch($user, PunchType::BreakEnd);

    Carbon::setTestNow(jst('2026-08-26 05:00'));
    punchService()->punch($user, PunchType::ClockOut);

    expect(Punch::query()->pluck('work_date')->map->toDateString()->unique()->all())
        ->toBe(['2026-08-25']);
});

test('JST日付境界: UTCの前日深夜でも勤務日はJSTで決まる', function () {
    $user = User::factory()->create();

    // UTC 2026-08-24 16:00 = JST 2026-08-25 01:00
    Carbon::setTestNow(Carbon::parse('2026-08-24 16:00:00', 'UTC'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-25');
});

test('退勤漏れがあっても閾値経過後は新しい勤務日の出勤を妨げない', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    // 退勤漏れのまま翌日 (最終打刻から24時間経過)

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-26')
        // 前日の未完了勤務はそのまま残る (F-10 アラートで解消)
        ->and(Punch::query()->where('type', PunchType::ClockOut)->count())->toBe(0)
        ->and(Punch::query()->count())->toBe(2);
});

test('閾値ちょうど経過した再出勤は許可される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 23:00'));
    punchService()->punch($user, PunchType::ClockIn);

    Carbon::setTestNow(jst('2026-08-26 07:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-26');
});

test('深夜出勤の退勤漏れ後、同一勤務日の再出勤は拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 00:30'));
    punchService()->punch($user, PunchType::ClockIn);

    // 8.5時間経過しているが JST 勤務日が同じ (1勤務日=1勤務)
    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'second work session');

test('締め済み月には出勤打刻できない', function () {
    $user = User::factory()->create();
    Closing::factory()->create(['year_month' => '2026-08']);

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'closed');

test('日跨ぎの退勤は勤務日の月で締め判定される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-31 22:00'));
    punchService()->punch($user, PunchType::ClockIn);

    Closing::factory()->create(['year_month' => '2026-08']);

    // 打刻の暦日は9月だが勤務日 8/31 の月が締め済みのため拒否
    Carbon::setTestNow(jst('2026-09-01 02:00'));
    punchService()->punch($user, PunchType::ClockOut);
})->throws(InvalidPunch::class, 'closed');

test('締め解除後の月には打刻できる', function () {
    $user = User::factory()->create();
    $admin = User::factory()->admin()->create();
    Closing::factory()->reopenedBy($admin)->create(['year_month' => '2026-08']);

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->exists)->toBeTrue();
});

test('勤務場所の既定値は前回の出勤打刻から引き継がれる', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn, WorkLocation::Remote);
    Carbon::setTestNow(jst('2026-08-25 18:00'));
    punchService()->punch($user, PunchType::ClockOut);

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_location)->toBe(WorkLocation::Remote);
});

test('初回打刻で勤務場所未指定なら office になる', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_location)->toBe(WorkLocation::Office);
});

test('再出勤閾値の起点は最終打刻(休憩開始が最終なら経過不足で拒否)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 23:00'));
    punchService()->punch($user, PunchType::BreakStart);

    // clock_in からは22時間だが最終打刻(break_start)から7時間59分
    Carbon::setTestNow(jst('2026-08-26 06:59'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'mispunch');

test('再出勤閾値は最終打刻から起算して経過すれば許可される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 23:00'));
    punchService()->punch($user, PunchType::BreakStart);

    Carbon::setTestNow(jst('2026-08-26 07:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-26');
});

test('閾値経過後の新セッションへの後続打刻は新しい勤務日に帰属する', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn); // 退勤漏れ

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-26 12:00'));
    punchService()->punch($user, PunchType::BreakStart);
    Carbon::setTestNow(jst('2026-08-26 12:45'));
    punchService()->punch($user, PunchType::BreakEnd);
    Carbon::setTestNow(jst('2026-08-26 18:00'));
    punchService()->punch($user, PunchType::ClockOut);

    // 後続打刻が旧セッション(8/25)に刺さらないこと
    expect(Punch::query()->whereDate('work_date', '2026-08-26')->count())->toBe(4)
        ->and(Punch::query()->whereDate('work_date', '2026-08-25')->pluck('type')->all())
        ->toBe([PunchType::ClockIn]);
});

test('月末日の日跨ぎ勤務は前月末日の勤務日に帰属する(締めなし)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-31 22:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-09-01 05:00'));
    punchService()->punch($user, PunchType::ClockOut);

    expect(Punch::query()->pluck('work_date')->map->toDateString()->unique()->all())
        ->toBe(['2026-08-31']);
});

test('翌月が締め済みでも勤務日の月が開いていれば打刻できる', function () {
    $user = User::factory()->create();
    Closing::factory()->create(['year_month' => '2026-09']);

    Carbon::setTestNow(jst('2026-08-31 22:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-09-01 02:00'));
    $punch = punchService()->punch($user, PunchType::ClockOut);

    expect($punch->work_date->toDateString())->toBe('2026-08-31');
});

test('前月が締め済みでも未完了セッションを残したまま新月の出勤はできる', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-31 22:00'));
    punchService()->punch($user, PunchType::ClockIn); // 退勤漏れ

    // 注: 実運用では未完了勤務が残る月は締められない (state-machines.md の
    // 締めガード。実装6の ClosingService が強制)。ここでは打刻側のガードが
    // 「新月の出勤を妨げない」ことだけを人工的な状態で検証している。
    Closing::factory()->create(['year_month' => '2026-08']);

    Carbon::setTestNow(jst('2026-09-01 09:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-09-01');
});

test('JST 0:00 ちょうどの変換境界 (UTC 15:00 = JST 翌日 0:00)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(Carbon::parse('2026-08-24 15:00:00', 'UTC'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-25');
});

test('JST 23:59:59 の変換境界 (UTC 14:59:59 = JST 当日)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(Carbon::parse('2026-08-24 14:59:59', 'UTC'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-24');
});

test('解除後に再締めされた月には打刻できない', function () {
    $user = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $closing = Closing::factory()->reopenedBy($admin)->create(['year_month' => '2026-08']);
    $closing->update([
        'closed_at' => now()->addMinutes(5),
        'closed_by' => $admin->id,
        'reopened_at' => null,
        'reopened_by' => null,
    ]);

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'closed');

test('解除と同一秒の再締めでも締め済みとして打刻拒否される', function () {
    $user = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $closing = Closing::factory()->reopenedBy($admin)->create(['year_month' => '2026-08']);
    // 同一秒の再締め (reopened_at を null に戻す)
    $closing->update(['reopened_at' => null, 'reopened_by' => null]);

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'closed');

test('退勤済セッションの翌日は閾値を待たずに出勤できる(finished に閾値は適用されない)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 23:50'));
    punchService()->punch($user, PunchType::ClockOut);

    // 最終打刻から20分後だが前日勤務は完了済みのため新勤務日を開始できる
    Carbon::setTestNow(jst('2026-08-26 00:10'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-26');
});

test('二重退勤は拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 18:00'));
    punchService()->punch($user, PunchType::ClockOut);
    punchService()->punch($user, PunchType::ClockOut);
})->throws(InvalidPunch::class, 'No open work session');

test('深夜出勤の同一勤務日再出勤は閾値内なら誤打刻として拒否される(ガード順序)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 00:30'));
    punchService()->punch($user, PunchType::ClockIn);

    // 7.5時間経過(閾値内)→ 同一勤務日ガードより先に誤打刻ガードで拒否
    Carbon::setTestNow(jst('2026-08-25 08:00'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'mispunch');

test('閾値経過後の再出勤で勤務場所未指定なら未完了セッションから継承する', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn, WorkLocation::Client); // 退勤漏れ

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_location)->toBe(WorkLocation::Client);
});

test('勤務場所の明示指定は前回値より優先される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn, WorkLocation::Remote);
    Carbon::setTestNow(jst('2026-08-25 18:00'));
    punchService()->punch($user, PunchType::ClockOut);

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn, WorkLocation::Client);

    expect($punch->work_location)->toBe(WorkLocation::Client);
});

test('勤務場所の既定値は他ユーザーの打刻から漏れない', function () {
    $other = User::factory()->create();
    Carbon::setTestNow(jst('2026-08-25 08:00'));
    punchService()->punch($other, PunchType::ClockIn, WorkLocation::Remote);

    $user = User::factory()->create();
    Carbon::setTestNow(jst('2026-08-25 09:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn);

    expect($punch->work_location)->toBe(WorkLocation::Office);
});

test('打刻が拒否された場合は打刻も監査ログも増えない(原子性)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-31 22:00'));
    punchService()->punch($user, PunchType::ClockIn);

    Closing::factory()->create(['year_month' => '2026-08']);

    Carbon::setTestNow(jst('2026-09-01 02:00'));
    try {
        punchService()->punch($user, PunchType::ClockOut);
    } catch (InvalidPunch) {
        // 期待どおり
    }

    expect(Punch::query()->count())->toBe(1)
        ->and(AuditLog::query()->count())->toBe(1);
});

test('監査ログには操作者と打刻内容が記録される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    $punch = punchService()->punch($user, PunchType::ClockIn, WorkLocation::Client);

    $log = AuditLog::query()->sole();

    expect($log->actor_id)->toBe($user->id)
        ->and($log->action)->toBe('punch.created')
        ->and($log->auditable_id)->toBe($punch->id)
        ->and($log->after)->toMatchArray([
            'type' => 'clock_in',
            'work_date' => '2026-08-25',
            'work_location' => 'client',
            'source' => 'web',
        ])
        // punched_at は UTC で記録される (ADR-0005): JST 09:00 = UTC 00:00
        ->and($log->after['punched_at'])->toBe('2026-08-25T00:00:00+00:00');
});

test('休憩は同一勤務内で複数回取れる', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);

    foreach ([['12:00', '12:30'], ['15:00', '15:15'], ['17:00', '17:10']] as [$start, $end]) {
        Carbon::setTestNow(jst("2026-08-25 {$start}"));
        punchService()->punch($user, PunchType::BreakStart);
        Carbon::setTestNow(jst("2026-08-25 {$end}"));
        punchService()->punch($user, PunchType::BreakEnd);
    }

    Carbon::setTestNow(jst('2026-08-25 18:00'));
    punchService()->punch($user, PunchType::ClockOut);

    expect(Punch::query()->count())->toBe(8)
        ->and(punchService()->currentState($user))->toBe(WorkSessionState::Finished);
});
