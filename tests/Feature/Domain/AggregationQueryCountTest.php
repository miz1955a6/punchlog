<?php

use App\Models\User;
use App\Services\AlertService;
use App\Services\AttendanceCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 非機能要件「50名 × 1年分で実用速度 (N+1 を作らない)」の回帰ガード。
 * 実測ではなくクエリ本数で守る。人数に比例して増えないことが要点。
 */
beforeEach(function () {
    Carbon::setTestNow(jst('2026-08-26 12:00'));
});

/**
 * @return array<int, User>
 */
function workforce(int $count, User $manager): array
{
    $users = [];

    for ($i = 0; $i < $count; $i++) {
        $user = User::factory()->managedBy($manager)->create(['name' => "社員{$i}"]);
        punchDay($user, '2026-08-03', '09:00', '18:30', [['12:00', '13:00']]);
        punchDay($user, '2026-08-04', '09:00', '18:30', [['12:00', '13:00']]);
        $users[] = $user;
    }

    return $users;
}

function countQueries(callable $operation): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $operation();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

test('月次集計は人数が増えてもクエリ本数が変わらない', function () {
    $manager = User::factory()->manager()->create();
    $few = collect(workforce(2, $manager));
    $many = collect(workforce(10, $manager))->merge($few);

    $calculator = app(AttendanceCalculator::class);

    $fewQueries = countQueries(fn () => $calculator->forUsers($few, '2026-08'));
    $manyQueries = countQueries(fn () => $calculator->forUsers($many, '2026-08'));

    expect($fewQueries)->toBe(1)
        ->and($manyQueries)->toBe(1);
});

test('アラート画面のクエリ本数は社員数に比例しない', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();

    workforce(3, $manager);
    $before = countQueries(fn () => app(AlertService::class)->forViewer($admin));

    workforce(12, $manager);
    $after = countQueries(fn () => app(AlertService::class)->forViewer($admin));

    // 12人増やしてもクエリは増えない (増えるなら 1人1クエリの N+1)
    expect($after)->toBe($before)
        ->and($after)->toBeLessThan(10);
});

test('給与CSVのクエリ本数は社員数に比例しない', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();

    workforce(3, $manager);
    $before = countQueries(fn () => $this->actingAs($admin)
        ->get(route('admin.closings.csv', ['month' => '2026-08'])));

    workforce(12, $manager);
    $after = countQueries(fn () => $this->actingAs($admin)
        ->get(route('admin.closings.csv', ['month' => '2026-08'])));

    expect($after)->toBe($before);
});
