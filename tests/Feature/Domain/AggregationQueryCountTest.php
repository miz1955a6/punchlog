<?php

use App\Models\Assignment;
use App\Models\User;
use App\Services\AlertService;
use App\Services\AttendanceCalculator;
use Illuminate\Support\Carbon;

/**
 * 非機能要件「50名 × 1年分で実用速度 (N+1 を作らない)」の回帰ガード。
 *
 * 実測時間ではなくクエリ本数で守る。人数に比例して増えないことに加えて、
 * 絶対値も固定する (「一定だが多い」状態に退行しても気づけるように)。
 */
beforeEach(function () {
    Carbon::setTestNow(jst('2026-08-26 12:00'));
});

/**
 * 打刻を持つ社員をまとめて作る。1人だけ精算幅つきのアサインを与えて、
 * 精算幅ウォッチ (アサインのある社員だけを回す分岐) も経路に含める。
 *
 * @return array<int, User>
 */
function staffWithPunches(int $count, User $manager, bool $withAssignment = false): array
{
    $users = [];

    for ($i = 0; $i < $count; $i++) {
        $user = User::factory()->managedBy($manager)->create();
        punchDay($user, '2026-08-03', '09:00', '18:30', [['12:00', '13:00']]);
        punchDay($user, '2026-08-04', '09:00', '18:30', [['12:00', '13:00']]);

        if ($withAssignment && $i === 0) {
            Assignment::factory()->create([
                'user_id' => $user->id,
                'starts_on' => '2026-08-01',
                'ends_on' => null,
                'settlement_min_hours' => 140,
                'settlement_max_hours' => 180,
            ]);
        }

        $users[] = $user;
    }

    return $users;
}

test('月次集計はまとめ取得で常に1クエリ', function () {
    $manager = User::factory()->manager()->create();
    $few = collect(staffWithPunches(2, $manager));
    $many = collect(staffWithPunches(10, $manager))->merge($few);

    $calculator = app(AttendanceCalculator::class);

    expect(countQueries(fn () => $calculator->forUsers($few, '2026-08')))->toBe(1)
        ->and(countQueries(fn () => $calculator->forUsers($many, '2026-08')))->toBe(1);
});

test('打刻のない社員を含めてもクエリは増えない', function () {
    $manager = User::factory()->manager()->create();
    $users = collect(staffWithPunches(2, $manager))
        ->merge([User::factory()->managedBy($manager)->create()]);

    $summaries = null;
    $queries = countQueries(function () use (&$summaries, $users) {
        $summaries = app(AttendanceCalculator::class)->forUsers($users, '2026-08');
    });

    expect($queries)->toBe(1)
        ->and($summaries[$users->last()->id]->actualMinutes)->toBe(0)
        ->and($summaries[$users->last()->id]->days)->toBeEmpty();
});

test('アラート画面のクエリ本数は社員数に比例しない', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();

    staffWithPunches(3, $manager, withAssignment: true);
    $before = countQueries(fn () => app(AlertService::class)->forViewer($admin));

    staffWithPunches(12, $manager, withAssignment: true);
    $after = countQueries(fn () => app(AlertService::class)->forViewer($admin));

    // 12人増やしても増えない。絶対値も固定する
    expect($after)->toBe($before)
        ->and($after)->toBe(6);
});

test('給与CSVのクエリ本数は社員数に比例しない', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();

    $export = fn () => $this->actingAs($admin)
        ->get(route('admin.closings.csv', ['month' => '2026-08']))
        ->assertOk();

    staffWithPunches(3, $manager);
    $before = countQueries($export);

    staffWithPunches(12, $manager);
    $after = countQueries($export);

    // 社員一覧 + 打刻のまとめ取得 + 監査ログの3本 (100人ごとに打刻取得が1本増える)
    expect($after)->toBe($before)
        ->and($after)->toBe(3);
});

test('メンバー一覧のクエリ本数は社員数に比例しない', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();

    $open = fn () => $this->actingAs($admin)->get(route('members.index'))->assertOk();

    staffWithPunches(3, $manager);
    $before = countQueries($open);

    staffWithPunches(12, $manager);
    $after = countQueries($open);

    // 社員一覧 + 上長の eager load + 打刻のまとめ取得 (100人ごとに1本増える)
    expect($after)->toBe($before)
        ->and($after)->toBe(3);
});
