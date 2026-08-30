<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-09
 */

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
    $member = User::factory()->manager()->managedBy($manager)->create();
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

test('上長の循環(A⇄B)は拒否される', function () {
    $a = User::factory()->manager()->create();
    $b = User::factory()->manager()->managedBy($a)->create();

    $a->manager_id = $b->id;
    $a->save();
})->throws(InvalidArgumentException::class, 'cycle');

test('manager/admin 以外のロールは上長に指定できない', function () {
    $employee = User::factory()->create();

    User::factory()->managedBy($employee)->create();
})->throws(InvalidArgumentException::class, 'manager or admin role');

test('active スコープは無効化ユーザーを除外する', function () {
    $active = User::factory()->create();
    User::factory()->deactivated()->create();

    expect(User::query()->active()->pluck('id')->all())->toBe([$active->id])
        ->and($active->isActive())->toBeTrue();
});
