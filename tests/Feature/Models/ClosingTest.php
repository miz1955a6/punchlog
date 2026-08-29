<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-06
 */

use App\Models\Closing;
use App\Models\User;

test('締め済み判定: 締め直後は closed', function () {
    $closing = Closing::factory()->create(['year_month' => '2026-07']);

    expect($closing->isClosed())->toBeTrue();
});

test('締め済み判定: 解除と再締めが同一秒でも状態は null 有無で確定する', function () {
    $admin = User::factory()->admin()->create();
    $closing = Closing::factory()->reopenedBy($admin)->create(['year_month' => '2026-06']);

    expect($closing->isClosed())->toBeFalse();

    // 同一秒の再締め (reopened_at を null に戻す)
    $closing->update(['closed_at' => now(), 'reopened_at' => null, 'reopened_by' => null]);

    expect($closing->refresh()->isClosed())->toBeTrue();
});

test('締め済み判定: 解除後は open、再締めで再び closed', function () {
    $admin = User::factory()->admin()->create();
    $closing = Closing::factory()->reopenedBy($admin)->create(['year_month' => '2026-07']);

    expect($closing->isClosed())->toBeFalse();

    $closing->update([
        'closed_at' => now()->addMinutes(2),
        'closed_by' => $admin->id,
        'reopened_at' => null,
        'reopened_by' => null,
    ]);

    expect($closing->refresh()->isClosed())->toBeTrue();
});
