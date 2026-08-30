<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-06
 */

use App\Enums\PunchType;
use App\Exceptions\InvalidClosing;
use App\Exceptions\InvalidPunch;
use App\Models\AuditLog;
use App\Models\Closing;
use App\Models\Punch;
use App\Models\User;
use App\Services\ClosingService;
use App\Services\CorrectionRequestService;
use Illuminate\Support\Carbon;

function closingService(): ClosingService
{
    return app(ClosingService::class);
}

beforeEach(function () {
    Carbon::setTestNow(jst('2026-09-10 10:00'));
});

test('締め: 前提条件を満たせば締められ、監査ログが残る', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', '18:00');

    $closing = closingService()->close($admin, '2026-08');

    expect($closing->isClosed())->toBeTrue()
        ->and($closing->closed_by)->toBe($admin->id)
        ->and(AuditLog::query()->where('action', 'closing.closed')->count())->toBe(1);
});

test('締め後はその月に打刻できない(締めガードの連動)', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    closingService()->close($admin, '2026-09');

    Carbon::setTestNow(jst('2026-09-10 11:00'));
    punchService()->punch($user, PunchType::ClockIn);
})->throws(InvalidPunch::class, 'closed');

test('締め: pending の修正申請が残っていれば締められない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    app(CorrectionRequestService::class)->submit($user, '2026-08-25', [
        ['type' => 'clock_in', 'punched_at' => '2026-08-25 09:00', 'work_location' => 'office'],
        ['type' => 'clock_out', 'punched_at' => '2026-08-25 18:00', 'work_location' => 'office'],
    ], '理由');

    closingService()->close($admin, '2026-08');
})->throws(InvalidClosing::class, 'Pending');

test('締め: 未完了勤務が残っていれば締められない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', null); // 退勤漏れ

    closingService()->close($admin, '2026-08');
})->throws(InvalidClosing::class, 'Incomplete');

test('締め: 二重の締めは拒否される', function () {
    $admin = User::factory()->admin()->create();
    closingService()->close($admin, '2026-08');

    closingService()->close($admin, '2026-08');
})->throws(InvalidClosing::class, 'already');

test('解除→再締めができ、状態が正しく遷移する', function () {
    $admin = User::factory()->admin()->create();

    $closing = closingService()->close($admin, '2026-08');
    expect($closing->isClosed())->toBeTrue();

    Carbon::setTestNow(jst('2026-09-10 10:05'));
    closingService()->reopen($admin, '2026-08');
    expect($closing->refresh()->isClosed())->toBeFalse();

    Carbon::setTestNow(jst('2026-09-10 10:10'));
    closingService()->close($admin, '2026-08');
    expect($closing->refresh()->isClosed())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'closing.closed')->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'closing.reopened')->count())->toBe(1)
        ->and(Closing::query()->count())->toBe(1); // 1行/月を維持
});

test('解除: 締められていない月は解除できない', function () {
    $admin = User::factory()->admin()->create();

    closingService()->reopen($admin, '2026-08');
})->throws(InvalidClosing::class, 'not closed');

test('解除: 最終週が翌月に食い込む月は、翌月が締め済みなら解除できない', function () {
    $admin = User::factory()->admin()->create();
    // 2026-08 の最終週 (8/30日曜起算) は 9月に食い込む
    closingService()->close($admin, '2026-08');
    closingService()->close($admin, '2026-09');

    closingService()->reopen($admin, '2026-08');
})->throws(InvalidClosing::class, 'reopen the next month');

test('解除: 月末が週の最終日なら翌月が締め済みでも解除できる', function () {
    Carbon::setTestNow(jst('2026-11-10 10:00'));
    $admin = User::factory()->admin()->create();
    // 2026-10-31 は土曜 (日曜起算の週の最終日) → 週は11月に食い込まない
    closingService()->close($admin, '2026-10');
    closingService()->close($admin, '2026-11');

    $closing = closingService()->reopen($admin, '2026-10');

    expect($closing->isClosed())->toBeFalse();
});

test('未完了勤務の件数は勤務日×ユーザー単位で数えられる', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    punchDay($userA, '2026-08-24', '09:00', null);
    punchDay($userA, '2026-08-25', '09:00', '18:00');
    punchDay($userB, '2026-08-25', '09:00', null);
    punchDay($userB, '2026-07-31', '09:00', null); // 対象月外

    expect(closingService()->incompleteSessionCount('2026-08'))->toBe(2);
});

test('締め: 前月が解除中でスピルする場合は締められない(迂回防止)', function () {
    $admin = User::factory()->admin()->create();
    // 2026-08 の最終週は 9月に食い込む
    closingService()->close($admin, '2026-08');
    closingService()->reopen($admin, '2026-08');

    closingService()->close($admin, '2026-09');
})->throws(InvalidClosing::class, 'close the previous month first');

test('締め: 前月に締め履歴がなければ順序を強制しない(初回運用)', function () {
    $admin = User::factory()->admin()->create();

    $closing = closingService()->close($admin, '2026-09');

    expect($closing->isClosed())->toBeTrue();
});

test('解除: 年跨ぎの翌月判定 (12月→翌1月)', function () {
    Carbon::setTestNow(jst('2027-01-10 10:00'));
    $admin = User::factory()->admin()->create();
    // 2026-12-31 は木曜 → 最終週は 2027-01 に食い込む
    closingService()->close($admin, '2026-12');
    closingService()->close($admin, '2027-01');

    closingService()->reopen($admin, '2026-12');
})->throws(InvalidClosing::class, 'reopen the next month');

test('スピル判定: monday 起算では月末日曜の月は食い込まない', function () {
    config()->set('attendance.statutory.week_starts_on', 'monday');
    Carbon::setTestNow(jst('2026-06-10 10:00'));
    $admin = User::factory()->admin()->create();
    // 2026-05-31 は日曜 = monday 起算の週の最終日
    closingService()->close($admin, '2026-05');
    closingService()->close($admin, '2026-06');

    $closing = closingService()->reopen($admin, '2026-05');

    expect($closing->isClosed())->toBeFalse();
});

test('未完了判定: 論理削除された退勤は無いものとして数える', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', '18:00');

    expect(closingService()->incompleteSessionCount('2026-08'))->toBe(0);

    Punch::query()->where('type', PunchType::ClockOut)->sole()->delete();

    expect(closingService()->incompleteSessionCount('2026-08'))->toBe(1);
});

test('未完了判定: 月境界ちょうどの勤務日を含み、隣月は含まない', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-01', '09:00', null);
    punchDay($user, '2026-08-31', '09:00', null);
    $other = User::factory()->create();
    punchDay($other, '2026-07-31', '09:00', null);
    punchDay($other, '2026-09-01', '09:00', null);

    expect(closingService()->incompleteSessionCount('2026-08'))->toBe(2);
});

test('処理済みの申請は締めをブロックしない', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();
    $user = User::factory()->managedBy($manager)->create();
    $service = app(CorrectionRequestService::class);

    $approved = $service->submit($user, '2026-08-24', [
        ['type' => 'clock_in', 'punched_at' => '2026-08-24 09:00', 'work_location' => 'office'],
        ['type' => 'clock_out', 'punched_at' => '2026-08-24 18:00', 'work_location' => 'office'],
    ], '承認される');
    $service->approve($manager, $approved);

    $rejected = $service->submit($user, '2026-08-25', [
        ['type' => 'clock_in', 'punched_at' => '2026-08-25 09:00', 'work_location' => 'office'],
        ['type' => 'clock_out', 'punched_at' => '2026-08-25 18:00', 'work_location' => 'office'],
    ], '差戻される');
    $service->reject($manager, $rejected, '確認して');

    $closing = closingService()->close($admin, '2026-08');

    expect($closing->isClosed())->toBeTrue();
});

test('無効化されたユーザーの未完了勤務も締めをブロックする (ADR-0009)', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', null);
    $user->forceFill(['deactivated_at' => now()])->save();

    closingService()->close($admin, '2026-08');
})->throws(InvalidClosing::class, 'Incomplete');

test('解除の監査ログに解除者と解除時刻が記録される', function () {
    $admin = User::factory()->admin()->create();
    closingService()->close($admin, '2026-08');
    closingService()->reopen($admin, '2026-08');

    $log = AuditLog::query()->where('action', 'closing.reopened')->sole();

    expect($log->actor_id)->toBe($admin->id)
        ->and($log->after['reopened_at'])->not->toBeNull();
});
