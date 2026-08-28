<?php

use Illuminate\Support\Facades\Route;

test('自己登録は開放していない (アカウントは管理者が発行する)', function () {
    expect(Route::has('register'))->toBeFalse();

    $this->get('/register')->assertNotFound();
    $this->post('/register', [
        'name' => '侵入者',
        'email' => 'intruder@punchlog.test',
        'password' => 'Password!23456',
        'password_confirmation' => 'Password!23456',
    ])->assertNotFound();

    $this->assertGuest();
});
