<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-11
 */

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

test('coversDate は時刻付きの Carbon でも最終日をカバーする', function () {
    $assignment = Assignment::factory()->create([
        'starts_on' => '2026-08-01',
        'ends_on' => '2026-08-31',
    ]);

    expect($assignment->coversDate(Carbon::parse('2026-08-31 09:30:00')))->toBeTrue();
});

test('期間が逆転したアサインは拒否される', function () {
    Assignment::factory()->create([
        'starts_on' => '2026-08-31',
        'ends_on' => '2026-08-01',
    ]);
})->throws(InvalidArgumentException::class, 'inverted');

test('同一ユーザーの期間重複は拒否される(継続中アサインとの重複を含む)', function () {
    $assignment = Assignment::factory()->create([
        'starts_on' => '2026-08-01',
        'ends_on' => null,
    ]);

    Assignment::factory()->create([
        'user_id' => $assignment->user_id,
        'starts_on' => '2026-09-01',
        'ends_on' => '2026-09-30',
    ]);
})->throws(InvalidArgumentException::class, 'overlaps');

test('期間が隣接するだけなら重複にならない', function () {
    $assignment = Assignment::factory()->create([
        'starts_on' => '2026-08-01',
        'ends_on' => '2026-08-31',
    ]);

    $next = Assignment::factory()->create([
        'user_id' => $assignment->user_id,
        'starts_on' => '2026-09-01',
        'ends_on' => null,
    ]);

    expect($next->exists)->toBeTrue();
});

test('ends_on が null のアサインは継続中として将来日付もカバーする', function () {
    $assignment = Assignment::factory()->create([
        'starts_on' => '2026-08-01',
        'ends_on' => null,
    ]);

    expect($assignment->coversDate(Carbon::parse('2027-12-31')))->toBeTrue()
        ->and($assignment->coversDate(Carbon::parse('2026-07-31')))->toBeFalse();
});
