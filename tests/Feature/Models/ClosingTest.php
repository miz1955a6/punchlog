<?php

use App\Models\Closing;
use App\Models\User;

test('締め済み判定: 締め直後は closed', function () {
    $closing = Closing::factory()->create(['year_month' => '2026-07']);

    expect($closing->isClosed())->toBeTrue();
});

test('締め済み判定: 解除後は open、再締めで再び closed', function () {
    $admin = User::factory()->admin()->create();
    $closing = Closing::factory()->reopenedBy($admin)->create(['year_month' => '2026-07']);

    expect($closing->isClosed())->toBeFalse();

    $closing->update(['closed_at' => now()->addMinutes(2), 'closed_by' => $admin->id]);

    expect($closing->refresh()->isClosed())->toBeTrue();
});
