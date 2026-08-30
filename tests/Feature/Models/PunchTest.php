<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-01
 */

use App\Enums\PunchSource;
use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Models\Punch;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

test('打刻は enum と日時にキャストされる', function () {
    $punch = Punch::factory()
        ->type(PunchType::ClockIn)
        ->at(Carbon::parse('2026-08-25 09:00:00', 'Asia/Tokyo')->utc())
        ->create(['work_location' => WorkLocation::Client]);

    $punch->refresh();

    expect($punch->type)->toBe(PunchType::ClockIn)
        ->and($punch->source)->toBe(PunchSource::Web)
        ->and($punch->work_location)->toBe(WorkLocation::Client)
        ->and($punch->work_date->toDateString())->toBe('2026-08-25')
        ->and($punch->punched_at->utc()->toDateTimeString())->toBe('2026-08-25 00:00:00');
});

test('同一勤務日の clock_in はDBの部分一意インデックスで二重登録できない', function () {
    $user = User::factory()->create();
    $at = Carbon::parse('2026-08-25 09:00:00', 'Asia/Tokyo')->utc();

    Punch::factory()->for($user)->type(PunchType::ClockIn)->at($at)->create();
    Punch::factory()->for($user)->type(PunchType::ClockIn)->at($at->copy()->addMinute())->create();
})->throws(QueryException::class);

test('break 系は同一勤務日に複数登録できる', function () {
    $user = User::factory()->create();
    $at = Carbon::parse('2026-08-25 12:00:00', 'Asia/Tokyo')->utc();

    Punch::factory()->for($user)->type(PunchType::BreakStart)->at($at)->create();
    Punch::factory()->for($user)->type(PunchType::BreakStart)->at($at->copy()->addHours(3))->create();

    expect(Punch::query()->count())->toBe(2);
});

test('論理削除済みの打刻は一意制約の対象外(修正による置き換えが可能)', function () {
    $user = User::factory()->create();
    $at = Carbon::parse('2026-08-25 09:00:00', 'Asia/Tokyo')->utc();

    $original = Punch::factory()->for($user)->type(PunchType::ClockIn)->at($at)->create();
    $original->delete();

    $replacement = Punch::factory()->for($user)->type(PunchType::ClockIn)
        ->at($at->copy()->addMinutes(5))->create();

    expect($replacement->exists)->toBeTrue()
        ->and(Punch::query()->count())->toBe(1)
        ->and(Punch::withTrashed()->count())->toBe(2);
});
