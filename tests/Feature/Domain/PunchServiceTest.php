<?php

use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Enums\WorkSessionState;
use App\Exceptions\InvalidPunch;
use App\Models\AuditLog;
use App\Models\Closing;
use App\Models\Punch;
use App\Models\User;
use App\Services\PunchService;
use Illuminate\Support\Carbon;

function jst(string $datetime): Carbon
{
    return Carbon::parse($datetime, 'Asia/Tokyo');
}

function service(): PunchService
{
    return app(PunchService::class);
}

test('出勤→休憩→休憩戻り→退勤の正常サイクルが記録される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn, WorkLocation::Client);

    Carbon::setTestNow(jst('2026-08-25 12:00'));
    service()->punch($user, PunchType::BreakStart);

    Carbon::setTestNow(jst('2026-08-25 13:00'));
    service()->punch($user, PunchType::BreakEnd);

    Carbon::setTestNow(jst('2026-08-25 18:15'));
    service()->punch($user, PunchType::ClockOut);

    $punches = Punch::query()->orderBy('punched_at')->get();

    expect($punches)->toHaveCount(4)
        ->and($punches->pluck('type')->all())->toBe([
            PunchType::ClockIn, PunchType::BreakStart, PunchType::BreakEnd, PunchType::ClockOut,
        ])
        // 全打刻が同一勤務日に帰属し、勤務場所は出勤打刻から継承される
        ->and($punches->pluck('work_date')->map->toDateString()->unique()->all())->toBe(['2026-08-25'])
        ->and($punches->pluck('work_location')->unique()->all())->toBe([WorkLocation::Client])
        ->and(AuditLog::query()->where('action', 'punch.created')->count())->toBe(4)
        ->and(service()->currentState($user))->toBe(WorkSessionState::NotStarted);
});

test('currentState は打刻列から導出される', function () {
    $user = User::factory()->create();

    expect(service()->currentState($user))->toBe(WorkSessionState::NotStarted);

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);
    expect(service()->currentState($user))->toBe(WorkSessionState::Working);

    Carbon::setTestNow(jst('2026-08-25 12:00'));
    service()->punch($user, PunchType::BreakStart);
    expect(service()->currentState($user))->toBe(WorkSessionState::OnBreak);

    Carbon::setTestNow(jst('2026-08-25 13:00'));
    service()->punch($user, PunchType::BreakEnd);
    expect(service()->currentState($user))->toBe(WorkSessionState::Working);
});

test('未出勤では休憩開始できない', function () {
    $user = User::factory()->create();

    service()->punch($user, PunchType::BreakStart);
})->throws(InvalidPunch::class, 'No open work session');

test('未出勤では退勤できない', function () {
    $user = User::factory()->create();

    service()->punch($user, PunchType::ClockOut);
})->throws(InvalidPunch::class, 'No open work session');

test('勤務中の再出勤(閾値内)は誤打刻として拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);

    Carbon::setTestNow(jst('2026-08-25 16:59'));
    service()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'mispunch');

test('勤務中(休憩外)の休憩終了は拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);
    service()->punch($user, PunchType::BreakEnd);
})->throws(InvalidPunch::class, 'not on break');

test('休憩中の休憩開始は拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 12:00'));
    service()->punch($user, PunchType::BreakStart);
    service()->punch($user, PunchType::BreakStart);
})->throws(InvalidPunch::class, 'Already on break');

test('休憩中の退勤は拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 12:00'));
    service()->punch($user, PunchType::BreakStart);
    service()->punch($user, PunchType::ClockOut);
})->throws(InvalidPunch::class, 'end the break first');

test('退勤済の当日に再出勤はできない(修正申請に誘導)', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 18:00'));
    service()->punch($user, PunchType::ClockOut);

    Carbon::setTestNow(jst('2026-08-25 19:00'));
    service()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'already finished');

test('退勤済の後に休憩打刻はできない', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 18:00'));
    service()->punch($user, PunchType::ClockOut);
    service()->punch($user, PunchType::BreakStart);
})->throws(InvalidPunch::class, 'No open work session');

test('日跨ぎ勤務は全打刻が出勤日の勤務日に帰属する', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 22:00'));
    service()->punch($user, PunchType::ClockIn);

    Carbon::setTestNow(jst('2026-08-26 01:00'));
    service()->punch($user, PunchType::BreakStart);

    Carbon::setTestNow(jst('2026-08-26 01:30'));
    service()->punch($user, PunchType::BreakEnd);

    Carbon::setTestNow(jst('2026-08-26 05:00'));
    service()->punch($user, PunchType::ClockOut);

    expect(Punch::query()->pluck('work_date')->map->toDateString()->unique()->all())
        ->toBe(['2026-08-25']);
});

test('JST日付境界: UTCの前日深夜でも勤務日はJSTで決まる', function () {
    $user = User::factory()->create();

    // UTC 2026-08-24 16:00 = JST 2026-08-25 01:00
    Carbon::setTestNow(Carbon::parse('2026-08-24 16:00:00', 'UTC'));
    $punch = service()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-25');
});

test('退勤漏れがあっても閾値経過後は新しい勤務日の出勤を妨げない', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);
    // 退勤漏れのまま翌日 (最終打刻から24時間経過)

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    $punch = service()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-26')
        // 前日の未完了勤務はそのまま残る (F-10 アラートで解消)
        ->and(Punch::query()->where('type', PunchType::ClockOut)->count())->toBe(0)
        ->and(Punch::query()->count())->toBe(2);
});

test('閾値ちょうど経過した再出勤は許可される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 23:00'));
    service()->punch($user, PunchType::ClockIn);

    Carbon::setTestNow(jst('2026-08-26 07:00'));
    $punch = service()->punch($user, PunchType::ClockIn);

    expect($punch->work_date->toDateString())->toBe('2026-08-26');
});

test('深夜出勤の退勤漏れ後、同一勤務日の再出勤は拒否される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 00:30'));
    service()->punch($user, PunchType::ClockIn);

    // 8.5時間経過しているが JST 勤務日が同じ (1勤務日=1勤務)
    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'second work session');

test('締め済み月には出勤打刻できない', function () {
    $user = User::factory()->create();
    Closing::factory()->create(['year_month' => '2026-08']);

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'closed');

test('日跨ぎの退勤は勤務日の月で締め判定される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-31 22:00'));
    service()->punch($user, PunchType::ClockIn);

    Closing::factory()->create(['year_month' => '2026-08']);

    // 打刻の暦日は9月だが勤務日 8/31 の月が締め済みのため拒否
    Carbon::setTestNow(jst('2026-09-01 02:00'));
    service()->punch($user, PunchType::ClockOut);
})->throws(InvalidPunch::class, 'closed');

test('締め解除後の月には打刻できる', function () {
    $user = User::factory()->create();
    $admin = User::factory()->admin()->create();
    Closing::factory()->reopenedBy($admin)->create(['year_month' => '2026-08']);

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    $punch = service()->punch($user, PunchType::ClockIn);

    expect($punch->exists)->toBeTrue();
});

test('勤務場所の既定値は前回の出勤打刻から引き継がれる', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn, WorkLocation::Remote);
    Carbon::setTestNow(jst('2026-08-25 18:00'));
    service()->punch($user, PunchType::ClockOut);

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    $punch = service()->punch($user, PunchType::ClockIn);

    expect($punch->work_location)->toBe(WorkLocation::Remote);
});

test('初回打刻で勤務場所未指定なら office になる', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    $punch = service()->punch($user, PunchType::ClockIn);

    expect($punch->work_location)->toBe(WorkLocation::Office);
});

test('休憩は同一勤務内で複数回取れる', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    service()->punch($user, PunchType::ClockIn);

    foreach ([['12:00', '12:30'], ['15:00', '15:15'], ['17:00', '17:10']] as [$start, $end]) {
        Carbon::setTestNow(jst("2026-08-25 {$start}"));
        service()->punch($user, PunchType::BreakStart);
        Carbon::setTestNow(jst("2026-08-25 {$end}"));
        service()->punch($user, PunchType::BreakEnd);
    }

    Carbon::setTestNow(jst('2026-08-25 18:00'));
    service()->punch($user, PunchType::ClockOut);

    expect(Punch::query()->count())->toBe(8)
        ->and(service()->currentState($user))->toBe(WorkSessionState::NotStarted);
});
