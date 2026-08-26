<?php

use App\Enums\Role;
use App\Models\User;

test('role は enum にキャストされ、既定は employee', function () {
    $user = User::factory()->create();

    expect($user->role)->toBe(Role::Employee)
        ->and($user->isAdmin())->toBeFalse()
        ->and($user->isManager())->toBeFalse();
});

test('manager と subordinates のリレーションが直属のみを返す', function () {
    $manager = User::factory()->manager()->create();
    $member = User::factory()->managedBy($manager)->create();
    $grandMember = User::factory()->managedBy($member)->create();

    expect($member->manager->is($manager))->toBeTrue()
        ->and($manager->subordinates->pluck('id')->all())->toBe([$member->id])
        ->and($manager->isManagerOf($member))->toBeTrue()
        ->and($manager->isManagerOf($grandMember))->toBeFalse();
});

test('自分自身を上長に設定できない', function () {
    $user = User::factory()->create();

    $user->manager_id = $user->id;
    $user->save();
})->throws(InvalidArgumentException::class);

test('active スコープは無効化ユーザーを除外する', function () {
    $active = User::factory()->create();
    User::factory()->deactivated()->create();

    expect(User::query()->active()->pluck('id')->all())->toBe([$active->id])
        ->and($active->isActive())->toBeTrue();
});
