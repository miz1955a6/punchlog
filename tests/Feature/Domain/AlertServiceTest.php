<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-10
 */

use App\Domain\Attendance\BusinessDays;
use App\Exceptions\MissingHolidayCalendar;
use App\Models\Assignment;
use App\Models\Closing;
use App\Models\User;
use App\Services\AlertService;
use Illuminate\Support\Carbon;

function alertService(): AlertService
{
    return app(AlertService::class);
}

beforeEach(function () {
    // 2026-08-26 (水) 12:00 JST。8月の祝日: 8/11 (山の日)
    Carbon::setTestNow(jst('2026-08-26 12:00'));
});

test('営業日判定: 土日と祝日と会社休日を除く', function () {
    config()->set('attendance.company_holidays', ['2026-08-14']);

    expect(BusinessDays::isBusinessDay('2026-08-25'))->toBeTrue()   // 火
        ->and(BusinessDays::isBusinessDay('2026-08-23'))->toBeFalse() // 日
        ->and(BusinessDays::isBusinessDay('2026-08-11'))->toBeFalse() // 祝日
        ->and(BusinessDays::isBusinessDay('2026-08-14'))->toBeFalse(); // 会社休日
});

test('打刻漏れ: 経過営業日のうち出勤打刻のない日が報告される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '山田', 'created_at' => jst('2026-07-01 09:00')]);
    // 8/24(月)・8/25(火) は打刻あり。それ以前の8月営業日は漏れ
    punchDay($user, '2026-08-24', '09:00', '18:00');
    punchDay($user, '2026-08-25', '09:00', '18:00');

    $missing = alertService()->forViewer($admin)['missing'];
    $row = collect($missing)->firstWhere('userName', '山田');

    // 今日(8/26)は含まれない。8/11(祝)・土日は含まれない
    expect($row['dates'])->toContain('2026-08-03')
        ->and($row['dates'])->not->toContain('2026-08-11')
        ->and($row['dates'])->not->toContain('2026-08-23')
        ->and($row['dates'])->not->toContain('2026-08-24')
        ->and($row['dates'])->not->toContain('2026-08-26');
});

test('打刻漏れ: 入社日より前の営業日は対象外', function () {
    $admin = User::factory()->admin()->create();
    // 8/25 入社 (created_at)
    $user = User::factory()->create(['name' => '新人', 'created_at' => jst('2026-08-25 09:00')]);

    $missing = alertService()->forViewer($admin)['missing'];
    $row = collect($missing)->firstWhere('userName', '新人');

    expect($row['dates'])->toBe(['2026-08-25']);
});

test('打刻漏れ: 未締めの前月の漏れも報告される (締めのブロッカー)', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '前月漏れ', 'created_at' => jst('2026-07-01 09:00')]);

    $missing = alertService()->forViewer($admin)['missing'];
    $row = collect($missing)->firstWhere('userName', '前月漏れ');

    expect($row['dates'])->toContain('2026-07-01')
        ->and($row['dates'])->not->toContain('2026-07-20'); // 海の日
});

test('打刻漏れ: 締め済みの前月は対象外', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '締め済み', 'created_at' => jst('2026-07-01 09:00')]);
    Closing::factory()->create(['year_month' => '2026-07']);

    $missing = alertService()->forViewer($admin)['missing'];
    $row = collect($missing)->firstWhere('userName', '締め済み');

    expect(collect($row['dates'])->filter(fn (string $date) => str_starts_with($date, '2026-07')))
        ->toBeEmpty();
});

test('打刻漏れ: 無効化ユーザーは対象外', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->deactivated()->create(['name' => '退職者', 'created_at' => jst('2026-07-01 09:00')]);

    $missing = alertService()->forViewer($admin)['missing'];

    expect(collect($missing)->firstWhere('userName', '退職者'))->toBeNull();
});

test('未退勤: 全期間の退勤なし勤務が報告され、無効化ユーザーも含む', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '佐藤']);
    punchDay($user, '2026-07-15', '09:00', null);
    $left = User::factory()->create(['name' => '退職済']);
    punchDay($left, '2026-08-20', '09:00', null);
    $left->forceFill(['deactivated_at' => now()])->save();

    $incomplete = alertService()->forViewer($admin)['incomplete'];

    expect(collect($incomplete)->pluck('userName')->all())->toContain('佐藤', '退職済')
        ->and(collect($incomplete)->firstWhere('userName', '佐藤')['workDate'])->toBe('2026-07-15');
});

test('営業日判定: 祝日が未設定の年は例外になる (誤警報の抑止)', function () {
    BusinessDays::isBusinessDay('2099-08-25');
})->throws(MissingHolidayCalendar::class, 'attendance.holidays.2099');

test('祝日未登録の年でもアラート画面は落ちず、該当セクションだけ止まる', function () {
    Carbon::setTestNow(jst('2028-01-05 12:00'));
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '打刻忘れ']);
    punchDay($user, '2028-01-04', '09:00', null);

    $alerts = alertService()->forViewer($admin);

    // 営業日が確定できない = 打刻漏れと精算幅は出せないが、画面ごと落とさない
    expect($alerts['calendarError'])->toContain('2028年')
        ->and($alerts['missing'])->toBe([])
        ->and($alerts['settlement'])->toBe([])
        ->and(collect($alerts['incomplete'])->pluck('userName')->all())->toContain('打刻忘れ');
});

test('未退勤: 勤務中 (最終打刻が閾値内) のセッションは報告されない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '勤務中']);
    // 現在 12:00。9:00 出勤 = 3時間経過で reclock_in_after_hours (8h) 未満
    punchDay($user, '2026-08-26', '09:00', null);

    $incomplete = alertService()->forViewer($admin)['incomplete'];

    expect(collect($incomplete)->firstWhere('userName', '勤務中'))->toBeNull();
});

test('未退勤: 今日の勤務日は閾値を過ぎていても報告されない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '長時間勤務']);
    // 現在 12:00。2:00 出勤 = 10時間経過だが、当日はまだ開いていて当然
    punchDay($user, '2026-08-26', '02:00', null);

    $incomplete = alertService()->forViewer($admin)['incomplete'];

    expect(collect($incomplete)->firstWhere('userName', '長時間勤務'))->toBeNull();
});

test('未退勤: 日跨ぎで未明まで勤務中なら前日分も報告されない', function () {
    Carbon::setTestNow(jst('2026-08-26 02:30'));
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '夜勤']);
    // 8/25 の勤務日で、最終打刻は 8/26 1:00 (1時間半前)
    punchDay($user, '2026-08-25', '17:00', null, [['00:30', '01:00']]);

    $incomplete = alertService()->forViewer($admin)['incomplete'];

    expect(collect($incomplete)->firstWhere('userName', '夜勤'))->toBeNull();
});

test('未退勤: 前日の勤務で閾値を過ぎたものは報告される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '打刻忘れ']);
    punchDay($user, '2026-08-25', '09:00', null);

    $incomplete = alertService()->forViewer($admin)['incomplete'];

    expect(collect($incomplete)->firstWhere('userName', '打刻忘れ')['workDate'])
        ->toBe('2026-08-25');
});

test('残業ウォッチ: 80%で注意・100%で警告、閾値未満は出ない', function () {
    $admin = User::factory()->admin()->create();

    // 警告: OT 2820分 (47h) = 平日12日 × 235分? → 単純化: 12日×OT235は作りにくいので
    // 平日日次OT240 (9:00-22:00 休憩1h) を日数で調整する
    $warning = User::factory()->create(['name' => '警告者']);
    foreach (['2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07',
        '2026-08-10', '2026-08-12', '2026-08-13', '2026-08-14', '2026-08-17',
        '2026-08-18', '2026-08-19'] as $date) {
        punchDay($warning, $date, '09:00', '22:00', [['12:00', '13:00']]); // OT240×12=2880
    }

    $caution = User::factory()->create(['name' => '注意者']);
    foreach (['2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07',
        '2026-08-10', '2026-08-12', '2026-08-13', '2026-08-14'] as $date) {
        punchDay($caution, $date, '09:00', '22:00', [['12:00', '13:00']]); // OT240×9=2160 (80%)
    }

    $safe = User::factory()->create(['name' => '正常者']);
    punchDay($safe, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);

    $overtime = collect(alertService()->forViewer($admin)['overtime']);

    expect($overtime->firstWhere('userName', '警告者')['level'])->toBe('warning')
        ->and($overtime->firstWhere('userName', '注意者')['level'])->toBe('caution')
        ->and($overtime->firstWhere('userName', '正常者'))->toBeNull();
});

test('精算幅ウォッチ: 見込みで下限割れ・上限超えが検知される', function () {
    $admin = User::factory()->admin()->create();

    // 8月の営業日20日、経過営業日 (8/26より前) 17日
    $below = User::factory()->create(['name' => '下限割れ']);
    Assignment::factory()->create([
        'user_id' => $below->id, 'client_name' => 'A社',
        'starts_on' => '2026-08-01', 'ends_on' => null,
        'settlement_min_hours' => 140, 'settlement_max_hours' => 180,
    ]);
    // 4日×8h=1920分 → 見込み 1920/17*20 ≈ 2259分 < 140h(8400分)
    foreach (['2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06'] as $date) {
        punchDay($below, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }

    $ok = User::factory()->create(['name' => '想定内']);
    Assignment::factory()->create([
        'user_id' => $ok->id, 'client_name' => 'B社',
        'starts_on' => '2026-08-01', 'ends_on' => null,
        'settlement_min_hours' => 140, 'settlement_max_hours' => 180,
    ]);
    // 17日×8h=8160 → 見込み 8160/17*20 = 9600分 (160h) 幅内
    foreach (BusinessDays::elapsedInMonth('2026-08', '2026-08-26') as $date) {
        punchDay($ok, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }

    $settlement = collect(alertService()->forViewer($admin)['settlement']);

    expect($settlement->firstWhere('userName', '下限割れ')['status'])->toBe('below')
        ->and($settlement->firstWhere('userName', '想定内')['status'])->toBe('ok');
});

test('精算幅ウォッチ: 見込みが幅にちょうど一致する日は 想定内 (割れでも超えでもない)', function () {
    // 「下限割れ」「上限超え」なので、ちょうど一致はどちらでもない。
    // ミューテーションテストで、この境界にテストが無いことが分かった
    // (`<` `>` を `<=` `>=` にしても誰も落ちなかった)
    $admin = User::factory()->admin()->create();
    $exact = User::factory()->create(['name' => 'ちょうど']);

    // 見込みは (経過営業日の実労働) / 経過営業日数 * 当月営業日数 なので、
    // 毎日 8h ちょうど働けば 8h × 当月営業日数 に一致する。
    // 精算幅をその値ちょうどに置き、見込みが両端に一致する状態を作る。
    // 営業日数を直接引くのは、祝日設定が変わっても前提が崩れないようにするため
    $hours = 8 * count(BusinessDays::inMonth('2026-08'));

    Assignment::factory()->create([
        'user_id' => $exact->id, 'client_name' => 'C社',
        'starts_on' => '2026-08-01', 'ends_on' => null,
        'settlement_min_hours' => $hours, 'settlement_max_hours' => $hours,
    ]);

    foreach (BusinessDays::elapsedInMonth('2026-08', '2026-08-26') as $date) {
        punchDay($exact, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }

    $row = collect(alertService()->forViewer($admin)['settlement'])
        ->firstWhere('userName', 'ちょうど');

    expect($row['projectedMinutes'])->toBe($row['maxMinutes'])
        ->and($row['projectedMinutes'])->toBe($row['minMinutes'])
        ->and($row['status'])->toBe('ok');
});

test('精算幅なしのアサイン・アサインなしユーザーはウォッチ対象外', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '幅なし']);
    Assignment::factory()->create([
        'user_id' => $user->id, 'client_name' => 'C社',
        'starts_on' => '2026-08-01', 'ends_on' => null,
        'settlement_min_hours' => null, 'settlement_max_hours' => null,
    ]);
    User::factory()->create(['name' => '社内勤務']);

    $settlement = collect(alertService()->forViewer($admin)['settlement']);

    expect($settlement)->toBeEmpty();
});

test('精算幅ウォッチ: 月内に複数アサインがあれば 1 件ずつ報告される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '乗り換え']);
    Assignment::factory()->create([
        'user_id' => $user->id, 'client_name' => '前社',
        'starts_on' => '2026-08-01', 'ends_on' => '2026-08-14',
        'settlement_min_hours' => 60, 'settlement_max_hours' => 80,
    ]);
    Assignment::factory()->create([
        'user_id' => $user->id, 'client_name' => '現社',
        'starts_on' => '2026-08-17', 'ends_on' => null,
        'settlement_min_hours' => 60, 'settlement_max_hours' => 80,
    ]);
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);
    punchDay($user, '2026-08-18', '09:00', '18:00', [['12:00', '13:00']]);

    $settlement = collect(alertService()->forViewer($admin)['settlement']);

    expect($settlement->pluck('clientName')->all())->toBe(['前社', '現社'])
        ->and($settlement->firstWhere('clientName', '前社')['actualMinutes'])->toBe(480)
        ->and($settlement->firstWhere('clientName', '現社')['actualMinutes'])->toBe(480);
});

test('精算幅ウォッチ: 月中開始のアサインはアサイン期間の営業日で按分される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '月中開始']);
    Assignment::factory()->create([
        'user_id' => $user->id, 'client_name' => 'D社',
        'starts_on' => '2026-08-17', 'ends_on' => null,
        'settlement_min_hours' => 140, 'settlement_max_hours' => 180,
    ]);

    $periodDays = array_values(array_filter(
        BusinessDays::inMonth('2026-08'),
        fn (string $date) => $date >= '2026-08-17',
    ));
    $elapsed = array_values(array_filter($periodDays, fn (string $date) => $date < '2026-08-26'));
    foreach ($elapsed as $date) {
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }

    $row = collect(alertService()->forViewer($admin)['settlement'])->firstWhere('clientName', 'D社');

    // 月全体の営業日で割ると見込みが過少になる。分母はアサイン期間で切り出す
    expect($row['actualMinutes'])->toBe(480 * count($elapsed))
        ->and($row['projectedMinutes'])->toBe(480 * count($periodDays))
        // 精算幅は月額契約なので営業日数比で日割りする。日割りしないと
        // フル稼働でも月中開始が常に「下限割れ見込み」になる
        ->and($row['minMinutes'])->toBe((int) round(140 * 60 * count($periodDays) / 20))
        ->and($row['status'])->toBe('ok');
});

test('精算幅ウォッチ: 休日出勤で見込みが水増しされない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '休日出勤']);
    Assignment::factory()->create([
        'user_id' => $user->id, 'client_name' => 'F社',
        'starts_on' => '2026-08-01', 'ends_on' => null,
        'settlement_min_hours' => 100, 'settlement_max_hours' => 300,
    ]);

    $elapsed = BusinessDays::elapsedInMonth('2026-08', '2026-08-26'); // 17日
    foreach ($elapsed as $date) {
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }
    foreach (['2026-08-08', '2026-08-09'] as $date) { // 土日
        punchDay($user, $date, '09:00', '18:00', [['12:00', '13:00']]);
    }

    $row = collect(alertService()->forViewer($admin)['settlement'])->firstWhere('clientName', 'F社');

    // 休日出勤は営業日の平均 (480分/日) に混ぜず、実績としてそのまま加算する。
    // 混ぜると 1営業日あたりが 536分に膨らみ、残り営業日の見込みが水増しされる
    $remaining = 20 - count($elapsed);
    expect($row['projectedMinutes'])->toBe(480 * count($elapsed) + 480 * 2 + 480 * $remaining);
});

test('精算幅ウォッチ: アサイン開始日当日の勤務が実績に含まれる', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '初日']);
    Assignment::factory()->create([
        'user_id' => $user->id, 'client_name' => 'E社',
        'starts_on' => '2026-08-03', 'ends_on' => null,
        'settlement_min_hours' => 140, 'settlement_max_hours' => 180,
    ]);
    punchDay($user, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);

    $row = collect(alertService()->forViewer($admin)['settlement'])->firstWhere('clientName', 'E社');

    expect($row['actualMinutes'])->toBe(480);
});

test('閲覧境界: 上長は直属の部下のみ、管理者は全員', function () {
    $manager = User::factory()->manager()->create();
    $member = User::factory()->managedBy($manager)->create(['name' => '部下']);
    $stranger = User::factory()->create(['name' => '他部署']);
    punchDay($member, '2026-08-20', '09:00', null);
    punchDay($stranger, '2026-08-20', '09:00', null);
    $admin = User::factory()->admin()->create();

    $managerView = collect(alertService()->forViewer($manager)['incomplete'])->pluck('userName');
    $adminView = collect(alertService()->forViewer($admin)['incomplete'])->pluck('userName');

    expect($managerView->all())->toContain('部下')
        ->and($managerView->all())->not->toContain('他部署')
        ->and($adminView->all())->toContain('部下', '他部署');
});
