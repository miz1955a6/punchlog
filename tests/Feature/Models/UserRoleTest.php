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

test('role と email_verified_at は一括代入で入らない (権限昇格の防止)', function () {
    // デプロイ手順が User::create([... 'role' => Admin ...]) を載せており、
    // 管理者のつもりで一般社員が作られていた。属性を個別に代入する必要がある。
    // 保存後の行を見ること: create() の戻り値は role を持たないだけで、
    // DB には default('employee') が入る。メモリ上のモデルでは昇格を検出できない
    $created = User::create([
        'name' => '一括代入',
        'email' => 'mass@example.test',
        'password' => 'secret-password',
        'role' => Role::Admin,
        'email_verified_at' => now(),
    ]);

    $stored = $created->fresh();

    expect($stored->role)->toBe(Role::Employee)
        ->and($stored->isAdmin())->toBeFalse()
        ->and($stored->email_verified_at)->toBeNull();

    $assigned = new User;
    $assigned->name = '個別代入';
    $assigned->email = 'assigned@example.test';
    $assigned->password = 'secret-password';
    $assigned->role = Role::Admin;
    $assigned->email_verified_at = now();
    $assigned->save();

    expect($assigned->fresh()->isAdmin())->toBeTrue();
});
