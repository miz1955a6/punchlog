<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Exceptions\InvalidUser;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ユーザー管理 (F-09)。アカウントの発行はここだけで行い、自己登録は開放しない。
 */
class UserController extends Controller
{
    public function index(Request $request, UserService $service): Response
    {
        $this->adminUser($request);

        $users = User::query()
            ->with('manager:id,name')
            ->orderBy('name')
            ->get();

        $blockers = $service->deactivationBlockers();

        return Inertia::render('admin/users', [
            // 発行直後の初期パスワードを1度だけ表示する (フラッシュなのでリロードで消える)
            'issuedCredential' => $request->session()->get('issuedCredential'),
            'users' => $users->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'managerId' => $user->manager_id,
                'managerName' => $user->manager?->name,
                'active' => $user->isActive(),
                // 無効化の前に管理者へ提示する注意点 (ADR-0009)
                'blockers' => $user->isActive() ? $blockers[$user->id] : null,
            ])->values(),
            'managerCandidates' => $users
                ->filter(fn (User $user) => $user->isActive() && in_array($user->role, Role::managerCapable(), true))
                ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])
                ->values(),
        ]);
    }

    public function store(Request $request, UserService $service): RedirectResponse
    {
        $admin = $this->adminUser($request);

        $validated = $this->normalizeEmail($request)->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'role' => ['required', Rule::enum(Role::class)],
            'manager_id' => ['nullable', 'integer', $this->activeUserRule()],
        ]);

        // 初期パスワードは管理者に一度だけ提示する。本人が設定画面で変更する前提
        $password = UserService::generatePassword();

        try {
            $user = $service->create($admin, [
                'name' => $validated['name'],
                'email' => $validated['email'],
                'role' => $validated['role'],
                'manager_id' => $validated['manager_id'] ?? null,
                'password' => $password,
            ]);
        } catch (InvalidUser $exception) {
            return back()->withErrors(['user' => __("user.{$exception->reason}")]);
        }

        return back()->with('issuedCredential', [
            'name' => $user->name,
            'email' => $user->email,
            'password' => $password,
        ]);
    }

    public function update(Request $request, User $user, UserService $service): RedirectResponse
    {
        $admin = $this->adminUser($request);

        $validated = $this->normalizeEmail($request)->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)->ignore($user->id)],
            'role' => ['required', Rule::enum(Role::class)],
            'manager_id' => ['nullable', 'integer', $this->activeUserRule()],
        ]);

        try {
            $service->update($admin, $user, $validated);
        } catch (InvalidUser $exception) {
            return back()->withErrors(['user' => __("user.{$exception->reason}")]);
        }

        return back();
    }

    public function deactivate(Request $request, User $user, UserService $service): RedirectResponse
    {
        $admin = $this->adminUser($request);

        try {
            $service->deactivate($admin, $user);
        } catch (InvalidUser $exception) {
            return back()->withErrors(['user' => __("user.{$exception->reason}")]);
        }

        return back();
    }

    public function reactivate(Request $request, User $user, UserService $service): RedirectResponse
    {
        $admin = $this->adminUser($request);
        $service->reactivate($admin, $user);

        return back();
    }

    /**
     * パスワードの再発行。本人がログインできなくなったときの管理者操作。
     */
    public function resetPassword(Request $request, User $user, UserService $service): RedirectResponse
    {
        $admin = $this->adminUser($request);

        $password = UserService::generatePassword();
        $service->resetPassword($admin, $user, $password);

        // 発行したパスワードは監査ログには残さない (ログから認証情報を復元させない)
        return back()->with('issuedCredential', [
            'name' => $user->name,
            'email' => $user->email,
            'password' => $password,
        ]);
    }

    /**
     * 大文字混じりのメールを弾かずに正規化する。管理者が Taro@Example.com と
     * 打っただけで「保存できません」と出るのは操作ミスに見えない
     */
    private function normalizeEmail(Request $request): Request
    {
        $email = $request->input('email');

        if (is_string($email)) {
            $request->merge(['email' => Str::lower(trim($email))]);
        }

        return $request;
    }

    /**
     * 上長に指定できるのは在籍中のユーザーだけ。無効化されたユーザーを指すと
     * 承認者が永久に不在になる (ADR-0009: 無効化で承認権を失う)
     */
    private function activeUserRule(): Exists
    {
        return Rule::exists(User::class, 'id')->whereNull('deactivated_at');
    }

    private function adminUser(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        abort_unless($user->isAdmin(), 403);

        return $user;
    }
}
