<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-03
 */

use App\Enums\CorrectionRequestStatus;
use App\Models\CorrectionRequest;
use App\Models\User;
use Illuminate\Database\QueryException;

test('before/after の打刻列は JSON として保存・復元される', function () {
    $request = CorrectionRequest::factory()->create();

    $request->refresh();

    expect($request->status)->toBe(CorrectionRequestStatus::Pending)
        ->and($request->after_punches)->toHaveCount(2)
        ->and($request->after_punches[0]['type'])->toBe('clock_in');
});

test('同一ユーザー・同一勤務日の pending 申請は1件しか作れない', function () {
    $user = User::factory()->create();

    CorrectionRequest::factory()->for($user)->create(['work_date' => '2026-08-25']);
    CorrectionRequest::factory()->for($user)->create(['work_date' => '2026-08-25']);
})->throws(QueryException::class);

test('処理済み(approved/rejected)申請があれば同一勤務日に新規 pending を作れる', function () {
    $user = User::factory()->create();
    $reviewer = User::factory()->manager()->create();

    CorrectionRequest::factory()->for($user)->rejectedBy($reviewer, '時刻を確認してください')
        ->create(['work_date' => '2026-08-25']);
    $second = CorrectionRequest::factory()->for($user)->create(['work_date' => '2026-08-25']);

    expect($second->exists)->toBeTrue()
        ->and(CorrectionRequest::query()->count())->toBe(2);
});
