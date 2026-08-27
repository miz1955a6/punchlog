<?php

use App\Enums\CorrectionRequestStatus;
use App\Enums\PunchSource;
use App\Enums\PunchType;
use App\Exceptions\InvalidCorrection;
use App\Models\AuditLog;
use App\Models\Closing;
use App\Models\CorrectionRequest;
use App\Models\Punch;
use App\Models\User;
use App\Services\AttendanceCalculator;
use App\Services\CorrectionRequestService;
use Illuminate\Support\Carbon;

function correctionService(): CorrectionRequestService
{
    return app(CorrectionRequestService::class);
}

/**
 * @param  array<int, array{0: string, 1: string}>  $rows  [type, 'Y-m-d H:i']
 * @return array<int, array{type: string, punched_at: string, work_location: string}>
 */
function afterPunches(array $rows, string $location = 'office'): array
{
    return array_map(fn (array $row) => [
        'type' => $row[0],
        'punched_at' => $row[1],
        'work_location' => $location,
    ], $rows);
}

beforeEach(function () {
    Carbon::setTestNow(jst('2026-08-26 12:00'));
});

test('申請の作成: before スナップショットと pending 状態で保存される', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', null); // 退勤漏れ

    $request = correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 09:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]), '退勤打刻を忘れたため');

    expect($request->status)->toBe(CorrectionRequestStatus::Pending)
        ->and($request->before_punches)->toHaveCount(1)
        ->and($request->before_punches[0]['type'])->toBe('clock_in')
        ->and($request->after_punches)->toHaveCount(2)
        ->and(AuditLog::query()->where('action', 'correction.requested')->count())->toBe(1);
});

test('申請の作成: 打刻順序が不正なら拒否される', function (array $rows) {
    $user = User::factory()->create();

    correctionService()->submit($user, '2026-08-25', afterPunches($rows), '理由');
})->throws(InvalidCorrection::class, 'valid punch sequence')->with([
    '退勤がない' => [[['clock_in', '2026-08-25 09:00']]],
    '休憩終了が先' => [[
        ['clock_in', '2026-08-25 09:00'],
        ['break_end', '2026-08-25 12:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]],
    '休憩が閉じない' => [[
        ['clock_in', '2026-08-25 09:00'],
        ['break_start', '2026-08-25 12:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]],
    '出勤が2回' => [[
        ['clock_in', '2026-08-25 09:00'],
        ['clock_in', '2026-08-25 10:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]],
    '同時刻の打刻' => [[
        ['clock_in', '2026-08-25 09:00'],
        ['clock_out', '2026-08-25 09:00'],
    ]],
]);

test('申請の作成: 未来の時刻は拒否される', function () {
    $user = User::factory()->create();

    correctionService()->submit($user, '2026-08-26', afterPunches([
        ['clock_in', '2026-08-26 09:00'],
        ['clock_out', '2026-08-26 23:00'], // 現在 12:00 より未来
    ]), '理由');
})->throws(InvalidCorrection::class, 'future');

test('申請の作成: 出勤時刻が対象勤務日に属さなければ拒否される', function () {
    $user = User::factory()->create();

    correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-26 09:00'],
        ['clock_out', '2026-08-26 10:00'],
    ]), '理由');
})->throws(InvalidCorrection::class, 'do not belong');

test('申請の作成: 締め済み月は拒否される', function () {
    $user = User::factory()->create();
    Closing::factory()->create(['year_month' => '2026-07']);

    correctionService()->submit($user, '2026-07-15', afterPunches([
        ['clock_in', '2026-07-15 09:00'],
        ['clock_out', '2026-07-15 18:00'],
    ]), '理由');
})->throws(InvalidCorrection::class, 'closed');

test('申請の作成: 同一勤務日の pending 重複は拒否される', function () {
    $user = User::factory()->create();
    $after = afterPunches([
        ['clock_in', '2026-08-25 09:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]);

    correctionService()->submit($user, '2026-08-25', $after, '1回目');
    correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 10:00'],
        ['clock_out', '2026-08-25 19:00'],
    ]), '2回目');
})->throws(InvalidCorrection::class, 'pending');

test('申請の作成: 現在の打刻と同一内容は拒否される', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', '18:00');

    correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 09:00'],
        ['clock_out', '2026-08-25 18:00'],
    ], 'office'), '理由');
})->throws(InvalidCorrection::class, 'identical');

test('申請の作成: 空の after は勤務日削除の申請として許可される', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', '18:00');

    $request = correctionService()->submit($user, '2026-08-25', [], '誤打刻のため削除');

    expect($request->after_punches)->toBe([])
        ->and($request->before_punches)->toHaveCount(2);
});

test('承認: 全置換で打刻が反映され、元打刻は申請に紐づいて論理削除される', function () {
    $user = User::factory()->create();
    $manager = User::factory()->manager()->create();
    $user->update(['manager_id' => $manager->id]);
    punchDay($user, '2026-08-25', '09:00', null); // 退勤漏れ

    $request = correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 09:00'],
        ['break_start', '2026-08-25 12:00'],
        ['break_end', '2026-08-25 13:00'],
        ['clock_out', '2026-08-25 18:00'],
    ], 'client'), '退勤打刻を忘れたため');

    correctionService()->approve($manager, $request);

    $request->refresh();
    $active = Punch::query()->orderBy('punched_at')->get();
    $trashed = Punch::onlyTrashed()->get();

    expect($request->status)->toBe(CorrectionRequestStatus::Approved)
        ->and($request->reviewed_by)->toBe($manager->id)
        ->and($active)->toHaveCount(4)
        ->and($active->every(fn (Punch $punch) => $punch->source === PunchSource::Correction))->toBeTrue()
        ->and($active->every(fn (Punch $punch) => $punch->correction_request_id === $request->id))->toBeTrue()
        ->and($trashed)->toHaveCount(1)
        ->and($trashed->first()->correction_request_id)->toBe($request->id)
        ->and(AuditLog::query()->where('action', 'correction.approved')->count())->toBe(1)
        // 集計にも反映される (実労働 8h)
        ->and(app(AttendanceCalculator::class)->forMonth($user, '2026-08')->actualMinutes)->toBe(480);
});

test('承認: 申請後に打刻が変わっていれば楽観ロックで拒否される', function () {
    $user = User::factory()->create();
    $manager = User::factory()->manager()->create();
    $user->update(['manager_id' => $manager->id]);
    punchDay($user, '2026-08-25', '09:00', null);

    $request = correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 09:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]), '理由');

    // 申請後に本人が別の打刻を追加した想定 (before が陳腐化)
    Punch::factory()->for($user)->type(PunchType::ClockOut)
        ->at(jst('2026-08-25 21:00')->utc())->create(['work_date' => '2026-08-25']);

    correctionService()->approve($manager, $request);
})->throws(InvalidCorrection::class, 'changed since');

test('承認: 申請後に締められた月は承認できない', function () {
    $user = User::factory()->create();
    $manager = User::factory()->manager()->create();
    $user->update(['manager_id' => $manager->id]);

    $request = correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 09:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]), '理由');

    Closing::factory()->create(['year_month' => '2026-08']);

    correctionService()->approve($manager, $request);
})->throws(InvalidCorrection::class, 'closed');

test('承認: 処理済みの申請は再承認できない', function () {
    $user = User::factory()->create();
    $manager = User::factory()->manager()->create();
    $user->update(['manager_id' => $manager->id]);

    $request = correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 09:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]), '理由');

    correctionService()->approve($manager, $request);
    correctionService()->approve($manager, $request->refresh());
})->throws(InvalidCorrection::class, 'already');

test('承認: 空の after で勤務日の打刻がすべて削除される', function () {
    $user = User::factory()->create();
    $manager = User::factory()->manager()->create();
    $user->update(['manager_id' => $manager->id]);
    punchDay($user, '2026-08-25', '09:00', '18:00');

    $request = correctionService()->submit($user, '2026-08-25', [], '誤打刻のため削除');
    correctionService()->approve($manager, $request);

    expect(Punch::query()->count())->toBe(0)
        ->and(Punch::onlyTrashed()->count())->toBe(2)
        ->and(app(AttendanceCalculator::class)->forMonth($user, '2026-08')->days)->toBeEmpty();
});

test('承認: 日跨ぎ勤務の修正も勤務日整合が保たれる', function () {
    $user = User::factory()->create();
    $manager = User::factory()->manager()->create();
    $user->update(['manager_id' => $manager->id]);

    $request = correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 22:00'],
        ['clock_out', '2026-08-26 05:00'],
    ]), '深夜勤務の記録漏れ');

    correctionService()->approve($manager, $request);

    expect(Punch::query()->pluck('work_date')->map->toDateString()->unique()->all())
        ->toBe(['2026-08-25']);
});

test('差戻し: コメントが記録され打刻は変わらない', function () {
    $user = User::factory()->create();
    $manager = User::factory()->manager()->create();
    $user->update(['manager_id' => $manager->id]);
    punchDay($user, '2026-08-25', '09:00', null);

    $request = correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 09:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]), '理由');

    correctionService()->reject($manager, $request, '時刻を確認してください');

    $request->refresh();
    expect($request->status)->toBe(CorrectionRequestStatus::Rejected)
        ->and($request->review_comment)->toBe('時刻を確認してください')
        ->and(Punch::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'correction.rejected')->count())->toBe(1);
});

test('差戻し後は同一勤務日に再申請できる', function () {
    $user = User::factory()->create();
    $manager = User::factory()->manager()->create();
    $user->update(['manager_id' => $manager->id]);

    $request = correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 09:00'],
        ['clock_out', '2026-08-25 18:00'],
    ]), '1回目');
    correctionService()->reject($manager, $request, '確認して');

    $second = correctionService()->submit($user, '2026-08-25', afterPunches([
        ['clock_in', '2026-08-25 09:30'],
        ['clock_out', '2026-08-25 18:30'],
    ]), '2回目');

    expect($second->status)->toBe(CorrectionRequestStatus::Pending)
        ->and(CorrectionRequest::query()->count())->toBe(2);
});
