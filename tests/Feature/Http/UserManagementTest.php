<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-08 F-09
 */

use App\Models\AuditLog;
use App\Models\CorrectionRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

test('ユーザー管理は管理者だけが開ける', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs(User::factory()->create())->get(route('admin.users.index'))->assertForbidden();
    $this->actingAs(User::factory()->manager()->create())->get(route('admin.users.index'))->assertForbidden();
    $this->actingAs($admin)->get(route('admin.users.index'))->assertOk();
});

test('社員登録: 作成され、初期パスワードが1度だけ表示される', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();

    $this->actingAs($admin)->post(route('admin.users.store'), [
        'name' => '新入 社員',
        'email' => 'newcomer@punchlog.test',
        'role' => 'employee',
        'manager_id' => $manager->id,
    ])->assertSessionHasNoErrors();

    $created = User::query()->where('email', 'newcomer@punchlog.test')->sole();
    $credential = session('issuedCredential');

    expect($created->role->value)->toBe('employee')
        ->and($created->manager_id)->toBe($manager->id)
        ->and($created->email_verified_at)->not->toBeNull()
        ->and($credential['password'])->toBeString()
        ->and(Hash::check($credential['password'], $created->password))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'user.created')->count())->toBe(1);
});

test('社員登録: 監査ログに初期パスワードは残さない', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->post(route('admin.users.store'), [
        'name' => '新入 社員',
        'email' => 'newcomer@punchlog.test',
        'role' => 'employee',
    ]);

    $log = AuditLog::query()->where('action', 'user.created')->sole();
    $password = session('issuedCredential')['password'];

    expect(json_encode($log->after))->not->toContain($password)
        ->and(array_keys($log->after))->not->toContain('password');
});

test('社員登録: メールアドレスの重複は拒否される', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['email' => 'taken@punchlog.test']);

    $this->actingAs($admin)->post(route('admin.users.store'), [
        'name' => '別人',
        'email' => 'taken@punchlog.test',
        'role' => 'employee',
    ])->assertSessionHasErrors('email');
});

test('更新: ロール変更と上長変更は別々の監査ログに残る', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();
    $user = User::factory()->create(['name' => '田中', 'email' => 'tanaka@punchlog.test']);

    $this->actingAs($admin)->patch(route('admin.users.update', $user), [
        'name' => '田中',
        'email' => 'tanaka@punchlog.test',
        'role' => 'manager',
        'manager_id' => $manager->id,
    ])->assertSessionHasNoErrors();

    $roleLog = AuditLog::query()->where('action', 'user.role_changed')->sole();
    $managerLog = AuditLog::query()->where('action', 'user.manager_changed')->sole();

    expect($user->refresh()->role->value)->toBe('manager')
        ->and($roleLog->before['role'])->toBe('employee')
        ->and($roleLog->after['role'])->toBe('manager')
        ->and($managerLog->before['manager_id'])->toBeNull()
        ->and($managerLog->after['manager_id'])->toBe($manager->id)
        ->and(AuditLog::query()->where('action', 'user.updated')->count())->toBe(0);
});

test('上長制約: 一般社員は上長に指定できない', function () {
    $admin = User::factory()->admin()->create();
    $employee = User::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->patch(route('admin.users.update', $user), [
        'name' => $user->name,
        'email' => $user->email,
        'role' => 'employee',
        'manager_id' => $employee->id,
    ])->assertSessionHasErrors('user');

    expect(session('errors')->first('user'))->toBe('上長には上長または管理者のみ指定できます。')
        ->and($user->refresh()->manager_id)->toBeNull();
});

test('上長制約: 自分自身は上長に指定できない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->manager()->create();

    $this->actingAs($admin)->patch(route('admin.users.update', $user), [
        'name' => $user->name,
        'email' => $user->email,
        'role' => 'manager',
        'manager_id' => $user->id,
    ])->assertSessionHasErrors('user');

    expect(session('errors')->first('user'))->toBe('自分自身を上長には設定できません。');
});

test('上長制約: 循環する上長設定は拒否される', function () {
    $admin = User::factory()->admin()->create();
    $top = User::factory()->manager()->create();
    $middle = User::factory()->manager()->create(['manager_id' => $top->id]);

    // top の上長を middle にすると top → middle → top の循環になる
    $this->actingAs($admin)->patch(route('admin.users.update', $top), [
        'name' => $top->name,
        'email' => $top->email,
        'role' => 'manager',
        'manager_id' => $middle->id,
    ])->assertSessionHasErrors('user');

    expect(session('errors')->first('user'))->toBe('上長の設定が循環しています。')
        ->and($top->refresh()->manager_id)->toBeNull();
});

test('ロール変更: 部下がいる上長は一般社員にできない', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();
    User::factory()->managedBy($manager)->create();

    $this->actingAs($admin)->patch(route('admin.users.update', $manager), [
        'name' => $manager->name,
        'email' => $manager->email,
        'role' => 'employee',
        'manager_id' => null,
    ])->assertSessionHasErrors('user');

    expect($manager->refresh()->role->value)->toBe('manager');
});

test('ロール変更: 最後の管理者は降格できない', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->patch(route('admin.users.update', $admin), [
        'name' => $admin->name,
        'email' => $admin->email,
        'role' => 'manager',
        'manager_id' => null,
    ])->assertSessionHasErrors('user');

    expect(session('errors')->first('user'))->toBe('管理者が最低1人必要です。')
        ->and($admin->refresh()->role->value)->toBe('admin');
});

test('無効化: 自分自身は無効化できない', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->admin()->create(); // 最後の管理者ではない状態にする

    $this->actingAs($admin)
        ->post(route('admin.users.deactivate', $admin))
        ->assertSessionHasErrors('user');

    expect(session('errors')->first('user'))->toBe('自分自身を無効化することはできません。')
        ->and($admin->refresh()->isActive())->toBeTrue();
});

test('無効化: 他の管理者は無効化できる (実行者が管理者として残るため)', function () {
    $admin = User::factory()->admin()->create();
    $other = User::factory()->admin()->create();

    $this->actingAs($admin)->post(route('admin.users.deactivate', $other))
        ->assertSessionHasNoErrors();

    expect($other->refresh()->isActive())->toBeFalse()
        ->and($admin->refresh()->isActive())->toBeTrue();
});

/**
 * ログイン済みの痕跡 (セッション・パスキー) を作る。
 */
function giveCredentials(User $user): void
{
    DB::table('sessions')->insert([
        'id' => "session-{$user->id}",
        'user_id' => $user->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'payload' => 'payload',
        'last_activity' => now()->getTimestamp(),
    ]);
    DB::table('passkeys')->insert([
        'user_id' => $user->id,
        'name' => 'MacBook',
        'credential_id' => "credential-{$user->id}",
        'credential' => json_encode(['id' => "credential-{$user->id}"]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

test('無効化: セッション・パスキー・remember token が即時失効する', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['remember_token' => 'keep-me-signed-in']);
    giveCredentials($user);

    $this->actingAs($admin)->post(route('admin.users.deactivate', $user))
        ->assertSessionHasNoErrors();

    expect($user->refresh()->isActive())->toBeFalse()
        ->and($user->remember_token)->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('passkeys')->where('user_id', $user->id)->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'user.deactivated')->count())->toBe(1);
});

test('再有効化: 監査ログが残りログインできる状態に戻る', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->deactivated()->create();

    $this->actingAs($admin)->post(route('admin.users.reactivate', $user))
        ->assertSessionHasNoErrors();

    expect($user->refresh()->isActive())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'user.reactivated')->count())->toBe(1);
});

test('無効化の前に、承認待ち・未退勤・部下の有無が提示される', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create(['name' => '退職予定']);
    User::factory()->managedBy($manager)->create();
    punchDay($manager, '2026-08-20', '09:00', null);
    CorrectionRequest::factory()->create([
        'user_id' => $manager->id,
        'work_date' => '2026-08-19',
        'status' => 'pending',
    ]);

    $response = $this->actingAs($admin)->get(route('admin.users.index'));
    $row = collect($response->viewData('page')['props']['users'])
        ->firstWhere('name', '退職予定');

    expect($row['blockers'])->toBe([
        'pendingCorrections' => 1,
        'incompleteSessions' => 1,
        'subordinates' => 1,
    ]);
});

test('パスワード再発行: 新しいパスワードが表示され、古いパスワードでは認証できない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->post(route('admin.users.resetPassword', $user))
        ->assertSessionHasNoErrors();

    $issued = session('issuedCredential')['password'];

    expect(Hash::check($issued, $user->refresh()->password))->toBeTrue()
        ->and(Hash::check('password', $user->password))->toBeFalse();
});

test('パスワード再発行: 操作は監査ログに残るが、パスワードは残らない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->post(route('admin.users.resetPassword', $user));

    $log = AuditLog::query()->where('action', 'user.password_reset')->sole();
    $issued = session('issuedCredential')['password'];

    // 管理者が本人になりすまして自分の申請を承認する経路を追跡できるようにする
    expect($log->actor_id)->toBe($admin->id)
        ->and($log->auditable_id)->toBe($user->id)
        ->and(json_encode($log->after))->not->toContain($issued)
        ->and(json_encode($log->before))->not->toContain($issued);
});

test('パスワード再発行: セッション・パスキー・remember token も失効する', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['remember_token' => 'keep-me-signed-in']);
    giveCredentials($user);

    $this->actingAs($admin)->post(route('admin.users.resetPassword', $user))
        ->assertSessionHasNoErrors();

    // 再発行の目的は締め出しなので、旧セッションが生きていると意味がない
    expect($user->refresh()->remember_token)->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('passkeys')->where('user_id', $user->id)->count())->toBe(0);
});

test('無効化: 二重送信しても退職日と監査ログが上書きされない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->post(route('admin.users.deactivate', $user));
    $deactivatedAt = $user->refresh()->deactivated_at;

    Carbon::setTestNow(now()->addDay());
    $this->actingAs($admin)->post(route('admin.users.deactivate', $user));

    expect($user->refresh()->deactivated_at?->toIso8601String())
        ->toBe($deactivatedAt?->toIso8601String())
        ->and(AuditLog::query()->where('action', 'user.deactivated')->count())->toBe(1);
});

test('再有効化: 既に有効なユーザーでは監査ログが増えない', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->post(route('admin.users.reactivate', $user));

    expect(AuditLog::query()->where('action', 'user.reactivated')->count())->toBe(0);
});

test('上長制約: 無効化されたユーザーは上長に指定できない', function () {
    $admin = User::factory()->admin()->create();
    $retired = User::factory()->manager()->deactivated()->create();
    $user = User::factory()->create();

    // 承認者が永久に不在になるため、フォーム外からの指定も弾く
    $this->actingAs($admin)->patch(route('admin.users.update', $user), [
        'name' => $user->name,
        'email' => $user->email,
        'role' => 'employee',
        'manager_id' => $retired->id,
    ])->assertSessionHasErrors('manager_id');

    expect($user->refresh()->manager_id)->toBeNull();
});

test('メールアドレスは大文字で入力しても正規化して保存される', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->post(route('admin.users.store'), [
        'name' => '新入 社員',
        'email' => ' Newcomer@Punchlog.test ',
        'role' => 'employee',
    ])->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'newcomer@punchlog.test')->exists())->toBeTrue();
});

test('最後の管理者は自分のアカウントを削除できない', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasErrors('profile');

    expect($admin->refresh()->isActive())->toBeTrue()
        ->and(auth()->check())->toBeTrue();
});
