<?php

use App\Models\User;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow(jst('2026-08-26 12:00'));
});

test('閲覧境界: 上長は直属の部下の勤怠を見られる', function () {
    $manager = User::factory()->manager()->create();
    $member = User::factory()->managedBy($manager)->create(['name' => '部下']);
    punchDay($member, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);

    $this->actingAs($manager)
        ->get(route('members.attendance', $member))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('attendance')
            ->where('member.name', '部下')
            ->where('totals.actualMinutes', 480));
});

test('閲覧境界: 上長は直属でない社員の勤怠を見られない', function () {
    $manager = User::factory()->manager()->create();
    $stranger = User::factory()->create();

    $this->actingAs($manager)
        ->get(route('members.attendance', $stranger))
        ->assertForbidden();
});

test('閲覧境界: 部下の部下は対象外 (連鎖しない)', function () {
    $top = User::factory()->manager()->create();
    $middle = User::factory()->manager()->managedBy($top)->create();
    $bottom = User::factory()->managedBy($middle)->create();

    $this->actingAs($top)
        ->get(route('members.attendance', $bottom))
        ->assertForbidden();
});

test('閲覧境界: 管理者は全社員の勤怠を見られる', function () {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create();

    $this->actingAs($admin)
        ->get(route('members.attendance', $member))
        ->assertOk();
});

test('閲覧境界: 一般社員は他人の勤怠を見られない', function () {
    $employee = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($employee)
        ->get(route('members.attendance', $other))
        ->assertForbidden();
});

test('閲覧境界: 自分自身は見られる', function () {
    $employee = User::factory()->create();

    $this->actingAs($employee)
        ->get(route('members.attendance', $employee))
        ->assertOk();
});

test('無効化された社員の勤怠も管理者は閲覧できる (保存義務があるため残す)', function () {
    $admin = User::factory()->admin()->create();
    $retired = User::factory()->deactivated()->create(['name' => '退職者']);
    punchDay($retired, '2026-08-03', '09:00', '18:00', [['12:00', '13:00']]);

    $this->actingAs($admin)
        ->get(route('members.attendance', $retired))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('member.name', '退職者')
            ->where('member.active', false));
});

test('月の指定が効き、不正な月は当月にフォールバックする', function () {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create();
    punchDay($member, '2026-07-15', '09:00', '18:00', [['12:00', '13:00']]);

    $this->actingAs($admin)
        ->get(route('members.attendance', ['member' => $member, 'month' => '2026-07']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('month', '2026-07')
            ->where('totals.actualMinutes', 480));

    $this->actingAs($admin)
        ->get(route('members.attendance', ['member' => $member, 'month' => 'bogus']))
        ->assertInertia(fn (Assert $page) => $page->where('month', '2026-08'));
});

test('自分の勤怠画面では member が null になる (修正申請の導線を出す側)', function () {
    $employee = User::factory()->create();

    $this->actingAs($employee)
        ->get(route('attendance.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('attendance')
            ->where('member', null));
});

test('アラートの各行から対象社員の勤怠へ辿れる (userId を持つ)', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '未退勤', 'created_at' => jst('2026-08-25 09:00')]);
    punchDay($user, '2026-08-24', '09:00', null);

    $this->actingAs($admin)
        ->get(route('alerts.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('incomplete.0.userId', $user->id)
            ->where('incomplete.0.userName', '未退勤'));
});
