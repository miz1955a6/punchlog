<?php

use App\Models\Assignment;
use Illuminate\Support\Carbon;

test('coversDate は期間の両端を含む', function () {
    $assignment = Assignment::factory()->create([
        'starts_on' => '2026-08-01',
        'ends_on' => '2026-08-31',
    ]);

    expect($assignment->coversDate(Carbon::parse('2026-08-01')))->toBeTrue()
        ->and($assignment->coversDate(Carbon::parse('2026-08-31')))->toBeTrue()
        ->and($assignment->coversDate(Carbon::parse('2026-07-31')))->toBeFalse()
        ->and($assignment->coversDate(Carbon::parse('2026-09-01')))->toBeFalse();
});

test('ends_on が null のアサインは継続中として将来日付もカバーする', function () {
    $assignment = Assignment::factory()->create([
        'starts_on' => '2026-08-01',
        'ends_on' => null,
    ]);

    expect($assignment->coversDate(Carbon::parse('2027-12-31')))->toBeTrue()
        ->and($assignment->coversDate(Carbon::parse('2026-07-31')))->toBeFalse();
});
