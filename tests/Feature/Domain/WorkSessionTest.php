<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-05
 */

use App\Domain\Attendance\WorkSession;
use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Models\Punch;
use App\Models\User;

/**
 * WorkSession は「その勤務日に何が起きたか」の唯一の解釈者 (Issue #28)。
 * 集計サービスがここを迂回して打刻列を読み直さないよう、境界はここで固定する。
 */
/**
 * @return array<string, mixed>
 */
function punchRow(PunchType $type, string $time, string $location = 'office'): array
{
    return [
        'type' => $type,
        'punched_at' => jst("2026-08-26 {$time}")->utc(),
        'work_date' => '2026-08-26',
        'source' => 'web',
        'work_location' => $location,
    ];
}

function sessionFor(User $user, string $workDate): WorkSession
{
    return WorkSession::fromPunches(
        Punch::query()->where('user_id', $user->id)->whereDate('work_date', $workDate)->get()
    );
}

test('出退勤の時刻は JST の暦時刻で返る (保存は UTC)', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-26', '09:00', '18:30');

    $session = sessionFor($user, '2026-08-26');

    expect($session->clockInAt()?->format('Y-m-d H:i'))->toBe('2026-08-26 09:00')
        ->and($session->clockOutAt()?->format('Y-m-d H:i'))->toBe('2026-08-26 18:30')
        ->and($session->clockInAt()?->timezone->getName())->toBe('Asia/Tokyo');
});

test('日跨ぎ勤務の退勤は翌日の時刻として返る', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-26', '22:00', '02:00');

    $session = sessionFor($user, '2026-08-26');

    expect($session->clockOutAt()?->format('Y-m-d H:i'))->toBe('2026-08-27 02:00')
        ->and($session->isComplete())->toBeTrue();
});

test('休憩区間は開始と終了の対で返り、実労働区間は休憩を除く', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-26', '09:00', '18:00', [['12:00', '13:00'], ['15:00', '15:15']]);

    $session = sessionFor($user, '2026-08-26');
    $breaks = $session->breakIntervals();
    $worked = $session->workedIntervals();

    expect($breaks)->toHaveCount(2)
        ->and($breaks[0][0]->format('H:i'))->toBe('12:00')
        ->and($breaks[0][1]->format('H:i'))->toBe('13:00')
        ->and($worked)->toHaveCount(3)
        ->and($worked[0][0]->format('H:i'))->toBe('09:00')
        ->and($worked[0][1]->format('H:i'))->toBe('12:00')
        ->and($worked[2][1]->format('H:i'))->toBe('18:00');
});

test('退勤打刻がない日は確定できず、実労働区間も空になる', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-26', '09:00', null, [['12:00', '13:00']]);

    $session = sessionFor($user, '2026-08-26');

    expect($session->isComplete())->toBeFalse()
        ->and($session->workedIntervals())->toBe([])
        ->and($session->clockInAt())->not->toBeNull()
        ->and($session->clockOutAt())->toBeNull();
});

test('対になっていない休憩開始が残る日は確定できない', function () {
    $user = User::factory()->create();
    $user->punches()->createMany([
        punchRow(PunchType::ClockIn, '09:00'),
        punchRow(PunchType::BreakStart, '12:00'),
        punchRow(PunchType::ClockOut, '18:00'),
    ]);

    expect(sessionFor($user, '2026-08-26')->isComplete())->toBeFalse();
});

test('勤務の窓を外れた休憩を含む日は確定できない', function () {
    $user = User::factory()->create();
    $user->punches()->createMany([
        punchRow(PunchType::ClockIn, '09:00'),
        punchRow(PunchType::BreakStart, '17:00'),
        // 退勤より後に終わる休憩
        punchRow(PunchType::BreakEnd, '19:00'),
        punchRow(PunchType::ClockOut, '18:00'),
    ]);

    expect(sessionFor($user, '2026-08-26')->isComplete())->toBeFalse();
});

test('休憩終了のない休憩開始が余る日は確定できない', function () {
    $user = User::factory()->create();
    $user->punches()->createMany([
        punchRow(PunchType::ClockIn, '09:00'),
        punchRow(PunchType::BreakStart, '12:00'),
        // 休憩開始が2つ続く (状態機械では作れないが、DB を直接触れば作れる)
        punchRow(PunchType::BreakStart, '12:30'),
        punchRow(PunchType::BreakEnd, '13:00'),
        punchRow(PunchType::ClockOut, '18:00'),
    ]);

    expect(sessionFor($user, '2026-08-26')->isComplete())->toBeFalse();
});

test('休憩開始のない休憩終了が余る日も確定できない', function () {
    $user = User::factory()->create();
    $user->punches()->createMany([
        punchRow(PunchType::ClockIn, '09:00'),
        punchRow(PunchType::BreakEnd, '12:00'),
        punchRow(PunchType::ClockOut, '18:00'),
    ]);

    // 開始だけを数えると素通りしてしまう非対称なケース
    expect(sessionFor($user, '2026-08-26')->isComplete())->toBeFalse();
});

test('勤務場所は最初の打刻ではなく出勤打刻のものを使う', function () {
    $user = User::factory()->create();
    $user->punches()->createMany([
        // 出勤より前に別の勤務場所の打刻が残っているケース
        punchRow(PunchType::BreakEnd, '08:00', 'office'),
        punchRow(PunchType::ClockIn, '09:00', 'client'),
        punchRow(PunchType::ClockOut, '18:00', 'client'),
    ]);

    expect(sessionFor($user, '2026-08-26')->workLocation())->toBe(WorkLocation::Client);
});
