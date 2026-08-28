<?php

use App\Enums\CorrectionRequestStatus;
use App\Enums\PunchType;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * DB 制約そのものの検証 (er-diagram.md)。
 *
 * アプリ層の検証を通さず DB へ直接 INSERT する。ドメインサービスのテストは
 * アプリ層が正しいことしか示せず、並行リクエストで同時に検証を通り抜けた場合の
 * 最後の砦は DB 制約だけになるため、ここは制約単体で確かめる。
 *
 * EXCLUDE / CHECK は PostgreSQL のみ。SQLite でも効く部分一意インデックスは
 * 両方で検証する。
 */
function isPostgres(): bool
{
    return DB::getDriverName() === 'pgsql';
}

function insertPunch(int $userId, PunchType $type, string $workDate, ?string $deletedAt = null): void
{
    DB::table('punches')->insert([
        'user_id' => $userId,
        'type' => $type->value,
        'punched_at' => '2026-08-26 00:00:00',
        'work_date' => $workDate,
        'source' => 'web',
        'work_location' => 'office',
        'deleted_at' => $deletedAt,
        'created_at' => '2026-08-26 00:00:00',
        'updated_at' => '2026-08-26 00:00:00',
    ]);
}

function insertCorrectionRequest(int $userId, string $workDate, CorrectionRequestStatus $status): void
{
    DB::table('correction_requests')->insert([
        'user_id' => $userId,
        'work_date' => $workDate,
        'before_punches' => json_encode([]),
        'after_punches' => json_encode([]),
        'reason' => '打刻漏れ',
        'status' => $status->value,
        'created_at' => '2026-08-26 00:00:00',
        'updated_at' => '2026-08-26 00:00:00',
    ]);
}

function insertAssignment(int $userId, string $startsOn, ?string $endsOn): void
{
    DB::table('assignments')->insert([
        'user_id' => $userId,
        'client_name' => 'テック商事',
        'starts_on' => $startsOn,
        'ends_on' => $endsOn,
        'created_at' => '2026-08-26 00:00:00',
        'updated_at' => '2026-08-26 00:00:00',
    ]);
}

test('打刻: 同一勤務日の出勤打刻は部分一意インデックスで1件に制限される', function () {
    $user = User::factory()->create();
    insertPunch($user->id, PunchType::ClockIn, '2026-08-26');

    expect(fn () => insertPunch($user->id, PunchType::ClockIn, '2026-08-26'))
        ->toThrow(QueryException::class);
});

test('打刻: 休憩は回数不定なので一意制約の対象外', function () {
    $user = User::factory()->create();
    insertPunch($user->id, PunchType::BreakStart, '2026-08-26');
    insertPunch($user->id, PunchType::BreakStart, '2026-08-26');

    expect(DB::table('punches')->count())->toBe(2);
});

test('打刻: 論理削除済みの打刻は一意制約の対象外 (修正申請で打刻を差し替えられる)', function () {
    $user = User::factory()->create();
    insertPunch($user->id, PunchType::ClockIn, '2026-08-26', deletedAt: '2026-08-26 01:00:00');
    insertPunch($user->id, PunchType::ClockIn, '2026-08-26');

    expect(DB::table('punches')->whereNull('deleted_at')->count())->toBe(1);
});

test('修正申請: 同一勤務日の pending は部分一意インデックスで1件に制限される', function () {
    $user = User::factory()->create();
    insertCorrectionRequest($user->id, '2026-08-26', CorrectionRequestStatus::Pending);

    expect(fn () => insertCorrectionRequest($user->id, '2026-08-26', CorrectionRequestStatus::Pending))
        ->toThrow(QueryException::class);
});

test('修正申請: 却下済みがあれば同じ勤務日に再申請できる', function () {
    $user = User::factory()->create();
    insertCorrectionRequest($user->id, '2026-08-26', CorrectionRequestStatus::Rejected);
    insertCorrectionRequest($user->id, '2026-08-26', CorrectionRequestStatus::Approved);
    insertCorrectionRequest($user->id, '2026-08-26', CorrectionRequestStatus::Pending);

    expect(DB::table('correction_requests')->count())->toBe(3);
});

test('アサイン: 期間の重なりは EXCLUDE 制約で拒否される', function () {
    $user = User::factory()->create();
    insertAssignment($user->id, '2026-08-01', null); // 継続中 = infinity

    expect(fn () => insertAssignment($user->id, '2026-09-01', null))
        ->toThrow(QueryException::class);
})->skip(fn () => ! isPostgres(), 'EXCLUDE 制約は PostgreSQL のみ');

test('アサイン: 隣接する期間 (重複なし) は登録できる', function () {
    $user = User::factory()->create();
    insertAssignment($user->id, '2026-08-01', '2026-08-14');
    insertAssignment($user->id, '2026-08-15', null);

    expect(DB::table('assignments')->count())->toBe(2);
})->skip(fn () => ! isPostgres(), 'EXCLUDE 制約は PostgreSQL のみ');

test('アサイン: 開始日 > 終了日は CHECK 制約で拒否される', function () {
    $user = User::factory()->create();

    expect(fn () => insertAssignment($user->id, '2026-08-31', '2026-08-01'))
        ->toThrow(QueryException::class);
})->skip(fn () => ! isPostgres(), 'CHECK 制約は PostgreSQL のみ');

test('ユーザー: 自分自身を上長にはできない (CHECK 制約)', function () {
    $user = User::factory()->create();

    expect(fn () => DB::table('users')->where('id', $user->id)->update(['manager_id' => $user->id]))
        ->toThrow(QueryException::class);
})->skip(fn () => ! isPostgres(), 'CHECK 制約は PostgreSQL のみ');
