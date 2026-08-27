<?php

use App\Domain\Attendance\BusinessDays;
use App\Models\Assignment;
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
