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

test('深夜帯は config で変更できる', function () {
    config()->set('attendance.night_shift', ['start' => '23:00', 'end' => '06:00']);
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '22:00', '06:00');

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->nightMinutes)->toBe(420); // 23:00〜6:00 の7時間
});

test('前月側で週40時間を超過した週の翌月分は全て法定外になる', function () {
    $user = User::factory()->create();
    // 2026-07-26(日)起算の週: 7/26〜7/31 各8h (金7/31で累計超過) + 8/1(土) 8h
    foreach (['2026-07-26', '2026-07-27', '2026-07-28', '2026-07-29', '2026-07-30', '2026-07-31', '2026-08-01'] as $date) {
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }

    $july = attendanceCalculator()->forMonth($user, '2026-07');
    $august = attendanceCalculator()->forMonth($user, '2026-08');

    // 超過発生日 7/31 は7月に、既超過状態の 8/1 は8月に帰属(締め済み月の不変性)
    expect($july->days->firstWhere('workDate', '2026-07-31')->overtimeMinutes)->toBe(480)
        ->and($august->days->firstWhere('workDate', '2026-08-01')->overtimeMinutes)->toBe(480)
        ->and($august->days->firstWhere('workDate', '2026-08-01')->statutoryMinutes)->toBe(0);
});

test('週は日曜起算でリセットされる(週7日勤務)', function () {
    $user = User::factory()->create();
    // 8/2(日)〜8/8(土) 各8h + 8/9(翌日曜) 8h
    foreach (['2026-08-02', '2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07', '2026-08-08', '2026-08-09'] as $date) {
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    // 8/7(金)で累計超過 480、8/8(土)も全て週次OT。8/9 は新しい週なので OT 0
    expect($month->days->firstWhere('workDate', '2026-08-07')->overtimeMinutes)->toBe(480)
        ->and($month->days->firstWhere('workDate', '2026-08-08')->overtimeMinutes)->toBe(480)
        ->and($month->days->firstWhere('workDate', '2026-08-09')->overtimeMinutes)->toBe(0)
        ->and($month->overtimeMinutes)->toBe(960);
});

test('week_starts_on を monday にすると日曜は前週に属する', function () {
    config()->set('attendance.statutory.week_starts_on', 'monday');
    $user = User::factory()->create();
    // 月曜起算の週 8/3(月)〜8/9(日) 各8h → 土曜・日曜が同一週で週次OT
    foreach (['2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07', '2026-08-08', '2026-08-09'] as $date) {
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    // 日曜起算なら 8/9 は新週で OT 0 になるはず。月曜起算なので OT 480
    expect($month->days->firstWhere('workDate', '2026-08-09')->overtimeMinutes)->toBe(480);
});

test('月60時間超の境界: ちょうど60時間は超過ゼロ', function () {
    $user = User::factory()->create();
    // 平日15日×日次OT240 = 3600分ちょうど
    $dates = [
        '2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07',
        '2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14',
        '2026-08-17', '2026-08-18', '2026-08-19', '2026-08-20', '2026-08-21',
    ];
    foreach ($dates as $date) {
        punchDay($user, $date, '09:00', '22:00', [['12:00', '13:00']]);
    }

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->overtimeMinutes)->toBe(3600)
        ->and($month->overtimeOverSixtyMinutes)->toBe(0);
});

test('月末日の日跨ぎ勤務の深夜と実労働は前月に帰属し翌月は空', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-31', '22:00', '05:00');

    $august = attendanceCalculator()->forMonth($user, '2026-08');
    $september = attendanceCalculator()->forMonth($user, '2026-09');

    expect($august->actualMinutes)->toBe(420)
        ->and($august->nightMinutes)->toBe(420)
        ->and($september->days)->toBeEmpty();
});

test('修正由来 (source=correction) の打刻も集計に算入される', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);

    // 退勤 18:00 を修正で 19:00 に置換した想定
    Punch::query()->where('type', PunchType::ClockOut)->sole()->delete();
    Punch::factory()->for($user)->type(PunchType::ClockOut)
        ->at(jst('2026-08-03 19:00')->utc())
        ->create(['work_date' => '2026-08-03', 'source' => 'correction']);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->actualMinutes)->toBe(540)
        ->and($day->overtimeMinutes)->toBe(60)
        ->and($day->incomplete)->toBeFalse();
});

test('丸め境界: 端数ちょうど30分は切り上げ、端数0はそのまま', function () {
    config()->set('attendance.rounding.mode', 'monthly_30min');

    $userA = User::factory()->create();
    punchDay($userA, '2026-08-03', '09:00', '18:30', [['12:00', '13:00']]); // OT 30
    $userB = User::factory()->create();
    punchDay($userB, '2026-08-03', '09:00', '20:00', [['12:00', '13:00']]); // OT 120

    expect(attendanceCalculator()->forMonth($userA, '2026-08')->roundedOvertimeMinutes)->toBe(60)
        ->and(attendanceCalculator()->forMonth($userB, '2026-08')->roundedOvertimeMinutes)->toBe(120);
});

test('monthly_30min 丸めと60h超区分の合成(内訳の和=合計)', function () {
    config()->set('attendance.rounding.mode', 'monthly_30min');
    $user = User::factory()->create();
    // 平日15日×OT240 (=3600) + 1日 OT59 → 月OT 3659、over60 = 59
    $dates = [
        '2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07',
        '2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14',
        '2026-08-17', '2026-08-18', '2026-08-19', '2026-08-20', '2026-08-21',
    ];
    foreach ($dates as $date) {
        punchDay($user, $date, '09:00', '22:00', [['12:00', '13:00']]);
    }
    punchDay($user, '2026-08-24', '09:00', '18:59', [['12:00', '13:00']]); // OT 59

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->overtimeMinutes)->toBe(3659)
        ->and($month->overtimeOverSixtyMinutes)->toBe(59)
        ->and($month->roundedOvertimeOverSixtyMinutes)->toBe(60)  // 59 → 切り上げ
        ->and($month->roundedOvertimeMinutes)->toBe(3660);        // 3600 + 60
});

test('休憩が深夜窓の境界と一致するケース', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '21:00', '24:00', [['22:00', '22:30']]);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    // 深夜帯 22:00〜24:00 のうち休憩30分を除いた90分
    expect($day->nightMinutes)->toBe(90)
        ->and($day->actualMinutes)->toBe(150);
});

test('勤務端点が深夜帯の境界ちょうどなら深夜ゼロ', function () {
    $userA = User::factory()->create();
    punchDay($userA, '2026-08-03', '20:00', '22:00'); // 22:00 終了
    $userB = User::factory()->create();
    punchDay($userB, '2026-08-03', '05:00', '09:00'); // 5:00 開始

    expect(attendanceCalculator()->forMonth($userA, '2026-08')->nightMinutes)->toBe(0)
        ->and(attendanceCalculator()->forMonth($userB, '2026-08')->nightMinutes)->toBe(0);
});

test('月初が日曜の月は前月分が一切混入しない', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-10-31', '09:00', '20:00', [['12:00', '13:00']]); // 前月末(土)
    punchDay($user, '2026-11-02', '09:00', '18:00', [['12:00', '13:00']]);

    $november = attendanceCalculator()->forMonth($user, '2026-11');

    expect($november->actualMinutes)->toBe(480)
        ->and($november->overtimeMinutes)->toBe(0);
});

test('週の途中の未完了日をスキップしても累計は正しく継続する', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]); // 月 8h
    punchDay($user, '2026-08-04', '09:00', null);                          // 火 未完了
    foreach (['2026-08-05', '2026-08-06', '2026-08-07', '2026-08-08'] as $date) {
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);    // 水〜土 8h×4
    }

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    // 完了5日の base 累計は 2400 ちょうど → 週次OTなし
    expect($month->overtimeMinutes)->toBe(0)
        ->and($month->incompleteCount)->toBe(1);
});

test('秒付き打刻は分未満切り捨てで集計される', function () {
    $user = User::factory()->create();
    Punch::factory()->for($user)->type(PunchType::ClockIn)
        ->at(jst('2026-08-03 09:00:30')->utc())->create(['work_date' => '2026-08-03']);
    Punch::factory()->for($user)->type(PunchType::ClockOut)
        ->at(jst('2026-08-03 18:00:20')->utc())->create(['work_date' => '2026-08-03']);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    // 8時間59分50秒 → 539分
    expect($day->actualMinutes)->toBe(539);
});

test('短時間勤務日の法定内はそのままの実労働時間', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '13:00');

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->statutoryMinutes)->toBe(240)
        ->and($day->overtimeMinutes)->toBe(0);
});

test('深夜帯を跨ぐ区間の秒切り捨ては1回だけ(深夜が実労働を下回らない)', function () {
    $user = User::factory()->create();
    // 22:30:40 〜 翌2:30:40 (秒付き・全区間が深夜帯内・0:00跨ぎ)
    Punch::factory()->for($user)->type(PunchType::ClockIn)
        ->at(jst('2026-08-03 22:30:40')->utc())->create(['work_date' => '2026-08-03']);
    Punch::factory()->for($user)->type(PunchType::ClockOut)
        ->at(jst('2026-08-04 02:30:40')->utc())->create(['work_date' => '2026-08-03']);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->actualMinutes)->toBe(240)
        ->and($day->nightMinutes)->toBe(240); // 窓ごとの切り捨てだと239になる
});

test('対になっていない休憩を含む日は確定不能として扱う', function () {
    $user = User::factory()->create();
    // 状態機械を経ない不整合データ (修正フローの障害を想定): break_end 欠落
    Punch::factory()->for($user)->type(PunchType::ClockIn)
        ->at(jst('2026-08-03 09:00')->utc())->create(['work_date' => '2026-08-03']);
    Punch::factory()->for($user)->type(PunchType::BreakStart)
        ->at(jst('2026-08-03 12:00')->utc())->create(['work_date' => '2026-08-03']);
    Punch::factory()->for($user)->type(PunchType::ClockOut)
        ->at(jst('2026-08-03 18:00')->utc())->create(['work_date' => '2026-08-03']);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    // 休憩を無視して9時間払う(過大計上)のではなく、確定不能で修正を促す
    expect($day->incomplete)->toBeTrue()
        ->and($day->actualMinutes)->toBe(0);
});

test('退勤より後の休憩を含む日は確定不能として扱う', function () {
    $user = User::factory()->create();
    Punch::factory()->for($user)->type(PunchType::ClockIn)
        ->at(jst('2026-08-03 09:00')->utc())->create(['work_date' => '2026-08-03']);
    Punch::factory()->for($user)->type(PunchType::ClockOut)
        ->at(jst('2026-08-03 18:00')->utc())->create(['work_date' => '2026-08-03']);
    Punch::factory()->for($user)->type(PunchType::BreakStart)
        ->at(jst('2026-08-03 18:30')->utc())->create(['work_date' => '2026-08-03']);
    Punch::factory()->for($user)->type(PunchType::BreakEnd)
        ->at(jst('2026-08-03 19:00')->utc())->create(['work_date' => '2026-08-03']);

    $day = attendanceCalculator()->forMonth($user, '2026-08')->days->sole();

    expect($day->incomplete)->toBeTrue();
});

test('日を跨がない深夜帯 config でも正しく判定される', function () {
    config()->set('attendance.night_shift', ['start' => '18:00', 'end' => '22:00']);
    $user = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);
    $other = User::factory()->create();
    punchDay($other, '2026-08-03', '17:00', '23:00');

    // 帯外の通常勤務は深夜0 (窓が1日全体を飲み込まないこと)
    expect(attendanceCalculator()->forMonth($user, '2026-08')->nightMinutes)->toBe(0)
        ->and(attendanceCalculator()->forMonth($other, '2026-08')->nightMinutes)->toBe(240);
});

test('year_month の形式が不正なら例外(ゼロ集計を黙って返さない)', function () {
    attendanceCalculator()->forMonth(User::factory()->create(), '2026-8');
})->throws(InvalidArgumentException::class, 'Y-m format');

test('他ユーザーの打刻は混入しない', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);
    punchDay($other, '2026-08-03', '09:00', '20:00', [['12:00', '13:00']]);

    $month = attendanceCalculator()->forMonth($user, '2026-08');

    expect($month->actualMinutes)->toBe(480)
        ->and($month->overtimeMinutes)->toBe(0);
});
