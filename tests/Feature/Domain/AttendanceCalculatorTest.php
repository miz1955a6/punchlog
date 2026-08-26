<?php

use App\Enums\PunchType;
use App\Models\Punch;
use App\Models\User;
use App\Services\AttendanceCalculator;

function attendanceCalculator(): AttendanceCalculator
{
    return app(AttendanceCalculator::class);
}

/**
 * 1勤務日分の打刻を作成する。時刻が直前の時刻より前なら翌日として扱う(日跨ぎ)。
 *
 * @param  array<int, array{0: string, 1: string}>  $breaks
 */
function punchDay(User $user, string $date, string $in, ?string $out, array $breaks = []): void
{
    $cursor = jst("{$date} {$in}");
    $make = function (PunchType $type, string $time) use ($user, $date, &$cursor): void {
        $at = jst("{$date} {$time}");
        while ($at->lt($cursor)) {
            $at = $at->addDay();
        }
        $cursor = $at->copy();
        Punch::factory()->for($user)->type($type)->at($at->utc())
            ->create(['work_date' => $date]);
    };

    $make(PunchType::ClockIn, $in);
    foreach ($breaks as [$start, $end]) {
        $make(PunchType::BreakStart, $start);
        $make(PunchType::BreakEnd, $end);
    }
    if ($out !== null) {
        $make(PunchType::ClockOut, $out);
    }
}

test('基本: 休憩控除後の実労働と日8時間超の法定外', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:15', [['12:00', '13:00']]);

    $month = attendanceCalculator()->forMonth($user, '2026-08');
    $day = $month->days->sole();

    expect($day->breakMinutes)->toBe(60)
        ->and($day->actualMinutes)->toBe(495)
        ->and($day->statutoryMinutes)->toBe(480)
        ->and($day->overtimeMinutes)->toBe(15)
        ->and($day->nightMinutes)->toBe(0)
        ->and($month->overtimeMinutes)->toBe(15);
});

test('ちょうど8時間は法定外ゼロ', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->actualMinutes)->toBe(480)
        ->and($day->overtimeMinutes)->toBe(0)
        ->and($day->statutoryMinutes)->toBe(480);
});

test('複数回の休憩がすべて控除される', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:00', [
        ['12:00', '12:30'], ['15:00', '15:15'], ['17:00', '17:15'],
    ]);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->breakMinutes)->toBe(60)
        ->and($day->actualMinutes)->toBe(480);
});

test('日跨ぎの深夜勤務: 22:00〜翌5:00 は全て深夜', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '22:00', '05:00');

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->workDate)->toBe('2026-08-03')
        ->and($day->actualMinutes)->toBe(420)
        ->and($day->nightMinutes)->toBe(420);
});

test('深夜帯の境界: 21:00〜23:00 は60分が深夜', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '21:00', '23:00');

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->nightMinutes)->toBe(60);
});

test('早朝側の深夜帯: 4:00〜6:00 出勤は60分が深夜', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '04:00', '06:00');

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->nightMinutes)->toBe(60);
});

test('深夜帯にかかる休憩は深夜時間からも控除される', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '22:00', '01:00', [['23:00', '23:30']]);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->actualMinutes)->toBe(150)
        ->and($day->nightMinutes)->toBe(150);
});

test('日跨ぎ休憩を挟む深夜勤務の深夜時間', function () {
    $user = User::factory()->create();
    // 22:00〜翌5:00、休憩 23:30〜翌0:30
    punchDay($user, '2026-08-03', '22:00', '05:00', [['23:30', '00:30']]);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->actualMinutes)->toBe(360)
        ->and($day->nightMinutes)->toBe(360);
});

test('週40時間超: 週6日目の労働は日8時間以内でも法定外になる', function () {
    $user = User::factory()->create();
    // 2026-08-02(日)起算の週: 月〜金 8h + 土 4h
    foreach (['2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07'] as $date) {
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }
    punchDay($user, '2026-08-08', '09:00', '13:00');

    $month = attendanceCalculator()->forMonth($user, '2026-08');
    $saturday = $month->days->firstWhere('workDate', '2026-08-08');

    expect($saturday->overtimeMinutes)->toBe(240)
        ->and($saturday->statutoryMinutes)->toBe(0)
        ->and($month->overtimeMinutes)->toBe(240)
        ->and($month->statutoryMinutes)->toBe(2400);
});

test('日8時間超と週40時間超は二重計上されない', function () {
    $user = User::factory()->create();
    // 月〜金 実労働9h (日次OT 60×5)。base は 8h×5=40h ちょうど
    foreach (['2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07'] as $date) {
        punchDay($user, $date, '09:00', '19:00', [['12:00', '13:00']]);
    }
    // 土 4h: base 累計が 40h を超えるため全て週次OT
    punchDay($user, '2026-08-08', '09:00', '13:00');

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    // 総OT = 日次 300 + 週次 240 (土曜の240が日次OTとしても数えられないこと)
    expect($month->overtimeMinutes)->toBe(540)
        ->and($month->days->firstWhere('workDate', '2026-08-07')->statutoryMinutes)->toBe(480)
        ->and($month->days->firstWhere('workDate', '2026-08-08')->overtimeMinutes)->toBe(240);
});

test('月跨ぎ週の週40時間超は超過発生日の月に帰属する', function () {
    $user = User::factory()->create();
    // 2026-08-30(日)起算の週: 8/30・8/31 + 9/1〜9/4 各8h → 累計超過は 9/4 に発生
    foreach (['2026-08-30', '2026-08-31', '2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04'] as $date) {
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }

    $august = attendanceCalculator()->forMonth($user, '2026-08');
    $september = attendanceCalculator()->forMonth($user, '2026-09');

    expect($august->overtimeMinutes)->toBe(0)
        ->and($august->actualMinutes)->toBe(960)
        ->and($september->overtimeMinutes)->toBe(480)
        ->and($september->days->firstWhere('workDate', '2026-09-04')->overtimeMinutes)->toBe(480)
        ->and($september->days->firstWhere('workDate', '2026-09-03')->overtimeMinutes)->toBe(0)
        // 8月分は9月の合計に混入しない
        ->and($september->actualMinutes)->toBe(1920);
});

test('月60時間超の割増区分が分離される', function () {
    $user = User::factory()->create();
    // 平日20日×実労働12h (日次OT 240×20 = 4800分 = 80h)
    $dates = [
        '2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07',
        '2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14',
        '2026-08-17', '2026-08-18', '2026-08-19', '2026-08-20', '2026-08-21',
        '2026-08-24', '2026-08-25', '2026-08-26', '2026-08-27', '2026-08-28',
    ];
    foreach ($dates as $date) {
        punchDay($user, $date, '09:00', '22:00', [['12:00', '13:00']]);
    }

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->overtimeMinutes)->toBe(4800)
        ->and($month->overtimeOverSixtyMinutes)->toBe(1200)
        ->and($month->statutoryMinutes)->toBe(9600)
        ->and($month->nightMinutes)->toBe(0);
});

test('未完了勤務日は集計から除外され件数が報告される', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);
    punchDay($user, '2026-08-04', '09:00', null); // 退勤漏れ

    $month = attendanceCalculator()->forMonth($user, '2026-08');
    $incomplete = $month->days->firstWhere('workDate', '2026-08-04');

    expect($month->incompleteCount)->toBe(1)
        ->and($incomplete->incomplete)->toBeTrue()
        ->and($incomplete->actualMinutes)->toBe(0)
        ->and($month->actualMinutes)->toBe(480);
});

test('未完了勤務日は週40時間の累計にも入らない', function () {
    $user = User::factory()->create();
    foreach (['2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07'] as $date) {
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }
    punchDay($user, '2026-08-08', '09:00', null); // 土曜: 退勤漏れ

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->overtimeMinutes)->toBe(0)
        ->and($month->incompleteCount)->toBe(1);
});

test('既定では丸めなし(分単位がそのまま給与用値になる)', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:45', [['12:00', '13:00']]);

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->overtimeMinutes)->toBe(45)
        ->and($month->roundedOvertimeMinutes)->toBe(45);
});

test('monthly_30min 丸め: 30分未満切り捨て・30分以上切り上げ(通達準拠)', function () {
    config()->set('attendance.rounding.mode', 'monthly_30min');
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:45', [['12:00', '13:00']]); // OT 45分
    punchDay($user, '2026-08-04', '21:00', '23:29'); // 深夜 89分

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->overtimeMinutes)->toBe(45)
        ->and($month->roundedOvertimeMinutes)->toBe(60)   // 45分 → 切り上げ
        ->and($month->nightMinutes)->toBe(89)
        ->and($month->roundedNightMinutes)->toBe(60);     // 端数29分 → 切り捨て
});

test('打刻のない月はゼロ集計', function () {
    $user = User::factory()->create();

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->days)->toBeEmpty()
        ->and($month->actualMinutes)->toBe(0)
        ->and($month->overtimeMinutes)->toBe(0)
        ->and($month->incompleteCount)->toBe(0);
});

test('論理削除された打刻は集計に入らない(修正で置換された退勤)', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);

    Punch::query()->where('type', PunchType::ClockOut)->sole()->delete();

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->days->sole()->incomplete)->toBeTrue()
        ->and($month->actualMinutes)->toBe(0);
});

test('他ユーザーの打刻は混入しない', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);
    punchDay($other, '2026-08-03', '09:00', '20:00', [['12:00', '13:00']]);

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->actualMinutes)->toBe(480)
        ->and($month->overtimeMinutes)->toBe(0);
});
