<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('ランディングページは未ログインでも表示される', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('welcome')
            ->where('auth.user', null));
});

test('ログイン済みならダッシュボードへの導線を出すため auth.user が渡る', function () {
    $user = User::factory()->create(['name' => '田中 大輔']);

    $this->actingAs($user)
        ->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('welcome')
            ->where('auth.user.name', '田中 大輔'));
});
