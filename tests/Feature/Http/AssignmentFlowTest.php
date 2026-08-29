<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-07 F-08 F-11
 */

use App\Exceptions\InvalidAssignment;
use App\Models\Assignment;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AssignmentService;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow(jst('2026-08-26 12:00'));
});

test('アサイン画面・アラート画面のアクセス制御', function () {
    $employee = User::factory()->create();
    $manager = User::factory()->manager()->create();
    $admin = User::factory()->admin()->create();

    $this->actingAs($employee)->get(route('admin.assignments.index'))->assertForbidden();
    $this->actingAs($manager)->get(route('admin.assignments.index'))->assertForbidden();
    $this->actingAs($admin)->get(route('admin.assignments.index'))->assertOk();

    $this->actingAs($employee)->get(route('alerts.index'))->assertForbidden();
    $this->actingAs($manager)->get(route('alerts.index'))->assertOk();
    $this->actingAs($admin)->get(route('alerts.index'))
        ->assertInertia(fn (Assert $page) => $page->component('alerts/index'));
});

test('アサイン登録: 作成され監査ログが残る', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->post(route('admin.assignments.store'), [
        'user_id' => $user->id,
        'client_name' => 'テック商事',
        'starts_on' => '2026-08-01',
        'ends_on' => null,
        'settlement_min_hours' => 140,
        'settlement_max_hours' => 180,
    ])->assertSessionHasNoErrors();

    $assignment = Assignment::query()->sole();
    $log = AuditLog::query()->where('action', 'assignment.created')->sole();

    expect($assignment->client_name)->toBe('テック商事')
        ->and($log->auditable_id)->toBe($assignment->id)
        ->and($log->after['client_name'])->toBe('テック商事');
});

test('アサイン登録: 期間重複は日本語エラー', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    Assignment::factory()->create([
        'user_id' => $user->id, 'starts_on' => '2026-08-01', 'ends_on' => null,
    ]);

    $this->actingAs($admin)->post(route('admin.assignments.store'), [
        'user_id' => $user->id,
        'client_name' => '別社',
        'starts_on' => '2026-09-01',
        'ends_on' => null,
    ])->assertSessionHasErrors('assignment');

    expect(session('errors')->first('assignment'))
        ->toBe('同じ社員の既存アサインと期間が重複しています。');
});

test('アサイン登録: 精算幅の下限=上限は許可される (固定時間の契約)', function () {
    // 弾くのは「下限>上限」だけ。ミューテーションテストで、この境界に
    // テストが無いことが分かった (`>` を `>=` にしても誰も落ちなかった)
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->post(route('admin.assignments.store'), [
        'user_id' => $user->id,
        'client_name' => 'テック商事',
        'starts_on' => '2026-08-01',
        'settlement_min_hours' => 160,
        'settlement_max_hours' => 160,
    ])->assertSessionHasNoErrors();

    expect(Assignment::query()->count())->toBe(1);
});

test('アサイン登録: 精算幅の下限>上限は拒否される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->post(route('admin.assignments.store'), [
        'user_id' => $user->id,
        'client_name' => 'テック商事',
        'starts_on' => '2026-08-01',
        'settlement_min_hours' => 180,
        'settlement_max_hours' => 140,
    ])->assertSessionHasErrors('assignment');

    expect(Assignment::query()->count())->toBe(0);
});

test('アサイン更新: 変更内容と before が監査ログに残る', function () {
    $admin = User::factory()->admin()->create();
    $assignment = Assignment::factory()->create([
        'client_name' => '旧社名', 'starts_on' => '2026-08-01', 'ends_on' => null,
    ]);

    $this->actingAs($admin)->patch(route('admin.assignments.update', $assignment), [
        'client_name' => '新社名',
        'ends_on' => '2026-12-31',
        'settlement_min_hours' => 130,
        'settlement_max_hours' => 170,
    ])->assertSessionHasNoErrors();

    $log = AuditLog::query()->where('action', 'assignment.updated')->sole();

    expect($assignment->refresh()->client_name)->toBe('新社名')
        ->and($log->before['client_name'])->toBe('旧社名')
        ->and($log->after['client_name'])->toBe('新社名');
});

test('アサイン更新: 上限を送らない部分更新でもマージ後の精算幅が検証される', function () {
    $admin = User::factory()->admin()->create();
    $assignment = Assignment::factory()->create([
        'starts_on' => '2026-08-01', 'ends_on' => null,
        'settlement_min_hours' => 140, 'settlement_max_hours' => 180,
    ]);

    $this->actingAs($admin)->patch(route('admin.assignments.update', $assignment), [
        'client_name' => $assignment->client_name,
        'settlement_min_hours' => 200, // 既存の上限 180 を超える
    ])->assertSessionHasErrors('assignment');

    expect($assignment->refresh()->settlement_min_hours)->toBe(140);
});

test('アサイン監査ログ: 日付は Y-m-d で記録される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)->post(route('admin.assignments.store'), [
        'user_id' => $user->id,
        'client_name' => 'テック商事',
        'starts_on' => '2026-08-01',
        'ends_on' => '2026-12-31',
    ])->assertSessionHasNoErrors();

    $log = AuditLog::query()->where('action', 'assignment.created')->sole();

    expect($log->after['starts_on'])->toBe('2026-08-01')
        ->and($log->after['ends_on'])->toBe('2026-12-31');
});

test('勤務表CSV: アサイン開始日当日の勤務が出力される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $assignment = Assignment::factory()->create([
        'user_id' => $user->id, 'starts_on' => '2026-08-10', 'ends_on' => '2026-08-12',
    ]);
    punchDay($user, '2026-08-10', '09:00', '18:00', [['12:00', '13:00']]); // 開始日当日
    punchDay($user, '2026-08-12', '09:00', '18:00', [['12:00', '13:00']]); // 終了日当日
    punchDay($user, '2026-08-13', '09:00', '18:00', [['12:00', '13:00']]); // 期間外

    $content = $this->actingAs($admin)
        ->get(route('admin.assignments.report', ['assignment' => $assignment, 'month' => '2026-08']))
        ->getContent();

    expect($content)->toContain('"2026-08-10"')
        ->and($content)->toContain('"2026-08-12"')
        ->and($content)->not->toContain('"2026-08-13"');
});

test('勤務表CSV: アサイン期間内の勤務のみが出力され監査される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $assignment = Assignment::factory()->create([
        'user_id' => $user->id, 'client_name' => 'テック商事',
        'starts_on' => '2026-08-10', 'ends_on' => null,
    ]);
    punchDay($user, '2026-08-05', '09:00', '18:00', [['12:00', '13:00']]); // 期間外
    punchDay($user, '2026-08-12', '09:00', '18:15', [['12:00', '13:00']], 'client'); // 期間内

    $response = $this->actingAs($admin)
        ->get(route('admin.assignments.report', ['assignment' => $assignment, 'month' => '2026-08']));

    $content = $response->getContent();

    $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    expect(str_starts_with($content, "\u{FEFF}"))->toBeTrue()
        ->and($content)->toContain('"2026-08-12","水","09:00","18:15","1:00","8:15","客先"')
        ->and($content)->not->toContain('2026-08-05')
        ->and($content)->toContain('"合計","","","","","8:15"')
        ->and(AuditLog::query()->where('action', 'work_report.exported')->count())->toBe(1);
});

test('勤務表CSV: 未退勤日は実働空欄+備考つきで出力される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $assignment = Assignment::factory()->create([
        'user_id' => $user->id, 'starts_on' => '2026-08-01', 'ends_on' => null,
    ]);
    punchDay($user, '2026-08-12', '09:00', null);

    $content = $this->actingAs($admin)
        ->get(route('admin.assignments.report', ['assignment' => $assignment, 'month' => '2026-08']))
        ->getContent();

    expect($content)->toContain('"2026-08-12","水","09:00","","","","社内","退勤打刻なし"');
});

test('勤務表CSV: 打刻のない日も行として出力される (客先が日数を突合できる)', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $assignment = Assignment::factory()->create([
        'user_id' => $user->id, 'starts_on' => '2026-08-10', 'ends_on' => '2026-08-12',
    ]);
    punchDay($user, '2026-08-12', '09:00', '18:00', [['12:00', '13:00']]);

    $content = $this->actingAs($admin)
        ->get(route('admin.assignments.report', ['assignment' => $assignment, 'month' => '2026-08']))
        ->getContent();

    expect($content)->toContain('"2026-08-10","月","","","","","",""')
        ->and($content)->toContain('"2026-08-11","火","","","","","",""')
        ->and($content)->toContain('"2026-08-12","水","09:00","18:00"');
});

test('勤務表CSV: month 不正は422・管理者以外は403', function () {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();
    $assignment = Assignment::factory()->create(['starts_on' => '2026-08-01', 'ends_on' => null]);

    $this->actingAs($admin)
        ->get(route('admin.assignments.report', ['assignment' => $assignment, 'month' => 'bogus']))
        ->assertSessionHasErrors('month');
    $this->actingAs($manager)
        ->get(route('admin.assignments.report', ['assignment' => $assignment, 'month' => '2026-08']))
        ->assertForbidden();
});

test('サービス直呼びでも期間逆転は typed 例外になる', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    app(AssignmentService::class)->create($admin, [
        'user_id' => $user->id,
        'client_name' => 'X社',
        'starts_on' => '2026-08-31',
        'ends_on' => '2026-08-01',
        'settlement_min_hours' => null,
        'settlement_max_hours' => null,
    ]);
})->throws(InvalidAssignment::class, 'inverted');
