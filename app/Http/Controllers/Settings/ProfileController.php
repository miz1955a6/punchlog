<?php

namespace App\Http\Controllers\Settings;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $this->authenticatedUser($request);

        $user->fill($request->validated());

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $this->authenticatedUser($request);

        // 管理者が0人になるとユーザー管理画面に誰も入れず、DB を直接触るまで
        // 復旧できない (ADR-0009 の「管理者は最低1人」を自己削除でも守る)
        if ($user->isAdmin() && ! User::query()->active()->where('role', Role::Admin)->whereKeyNot($user->id)->exists()) {
            return back()->withErrors(['profile' => __('user.last_admin')]);
        }

        Auth::logout();

        // 勤怠記録の保存義務(労基法109条)のため物理削除しない。
        // アカウントは無効化し、打刻・監査ログは残す (ADR-0009)。
        $user->forceFill(['deactivated_at' => now()])->save();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
