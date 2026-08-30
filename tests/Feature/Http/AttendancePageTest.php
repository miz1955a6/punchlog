<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-02
 */

use App\Enums\PunchType;
use App\Models\User;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

test('ゲストは勤怠画面にアクセスできない', function () {
    $this->get(route('attendance.index'))->assertRedirect(route('login'));
});

test('勤怠画面は月次集計を返す', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-25 18:15'));
    punchService()->punch($user, PunchType::ClockOut);

    $this->actingAs($user)->get(route('attendance.index', ['month' => '2026-08']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('attendance')
            ->where('month', '2026-08')
            ->where('prevMonth', '2026-07')
            ->where('nextMonth', '2026-09')
            ->has('days', 1)
            ->where('days.0.date', '2026-08-25')
            ->where('days.0.clockIn', '09:00')
            ->where('days.0.clockOut', '18:15')
            ->where('days.0.actualMinutes', 555)
            ->where('totals.actualMinutes', 555)
            ->where('totals.overtimeMinutes', 75));
});

test('month パラメータが不正なら現在月にフォールバックする', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 12:00'));
    $this->actingAs($user)->get(route('attendance.index', ['month' => '2026-8']))
        ->assertInertia(fn (Assert $page) => $page->where('month', '2026-08'));
});

test('month パラメータが配列でも500にならず現在月にフォールバックする', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 12:00'));
    $this->actingAs($user)->get(route('attendance.index').'?month[]=2026-08')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('month', '2026-08'));
});

test('他ユーザーの勤怠は表示されない', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($other, PunchType::ClockIn);

    $this->actingAs($user)->get(route('attendance.index', ['month' => '2026-08']))
        ->assertInertia(fn (Assert $page) => $page->has('days', 0));
});
