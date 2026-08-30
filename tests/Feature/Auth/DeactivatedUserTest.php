<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-09
 */

use App\Models\User;

test('無効化されたユーザーはアクセス時に強制ログアウトされる', function () {
    $user = User::factory()->deactivated()->create();

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertRedirect(route('login'));
    $this->assertGuest();
});

test('無効化されたユーザーはパスワードログインできない', function () {
    $user = User::factory()->deactivated()->create();

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertGuest();
});

test('有効なユーザーはダッシュボードにアクセスできる', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/dashboard')->assertOk();
});
