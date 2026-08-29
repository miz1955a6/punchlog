<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-01
 */

use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Models\Punch;
use App\Models\User;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

test('ゲストは打刻ダッシュボードにアクセスできない', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('ダッシュボードは現在状態と本日の打刻を返す', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn);

    Carbon::setTestNow(jst('2026-08-25 10:00'));
    $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('state', 'working')
            ->where('workDate', '2026-08-25')
            ->has('punches', 1)
            ->where('punches.0.type', 'clock_in')
            ->where('punches.0.time', '09:00'));
});

test('日跨ぎ勤務中は前日の勤務日のセッションが表示される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 22:00'));
    punchService()->punch($user, PunchType::ClockIn);

    Carbon::setTestNow(jst('2026-08-26 01:00'));
    $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('state', 'working')
            ->where('workDate', '2026-08-25'));
});

test('退勤漏れの翌日は新しい勤務日として表示され、前日分が警告される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn); // 退勤漏れ

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('state', 'not_started')       // 出勤ボタンが提示される
            ->where('workDate', '2026-08-26')
            ->where('staleSessionDate', '2026-08-25')
            ->has('punches', 0));
});

test('日跨ぎ勤務を朝退勤した直後は退勤済と打刻履歴が表示される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 22:00'));
    punchService()->punch($user, PunchType::ClockIn);
    Carbon::setTestNow(jst('2026-08-26 07:00'));
    punchService()->punch($user, PunchType::ClockOut);

    Carbon::setTestNow(jst('2026-08-26 08:00'));
    $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('state', 'finished')
            ->where('workDate', '2026-08-25')
            ->has('punches', 2));
});

test('退勤漏れ時の出勤の既定勤務場所は前セッションから継承される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    punchService()->punch($user, PunchType::ClockIn, WorkLocation::Client);

    Carbon::setTestNow(jst('2026-08-26 09:00'));
    $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('defaultLocation', 'client'));
});

test('打刻POSTで出勤が記録される', function () {
    $user = User::factory()->create();

    Carbon::setTestNow(jst('2026-08-25 09:00'));
    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('punch.store'), ['type' => 'clock_in', 'work_location' => 'client'])
        ->assertRedirect(route('dashboard'));

    $punch = Punch::query()->sole();
    expect($punch->type)->toBe(PunchType::ClockIn)
        ->and($punch->work_location->value)->toBe('client');
});

test('打刻順序の違反は日本語エラーメッセージで返る', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('punch.store'), ['type' => 'clock_out'])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasErrors('punch');

    expect(session('errors')->first('punch'))->toBe('出勤打刻がありません。先に出勤してください。')
        ->and(Punch::query()->count())->toBe(0);
});

test('不正な打刻種別はバリデーションエラーになる', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('punch.store'), ['type' => 'teleport'])
        ->assertSessionHasErrors('type');
});
