<?php

use App\Models\User;

test('無効化されたユーザーはアクセス時に強制ログアウトされる', function () {
    $user = User::factory()->deactivated()->create();

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertRedirect(route('login'));
    $this->assertGuest();
});

test('有効なユーザーはダッシュボードにアクセスできる', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/dashboard')->assertOk();
});
