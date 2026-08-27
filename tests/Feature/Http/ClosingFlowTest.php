<?php

use App\Models\AuditLog;
use App\Models\Closing;
use App\Models\User;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow(jst('2026-09-10 10:00'));
});

test('締め画面: 管理者以外は403', function () {
    $employee = User::factory()->create();
    $manager = User::factory()->manager()->create();

    $this->actingAs($employee)->get(route('admin.closings.index'))->assertForbidden();
    $this->actingAs($manager)->get(route('admin.closings.index'))->assertForbidden();
});

test('締め画面: 状態とブロッカー件数を返す', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', null); // 未完了

    $this->actingAs($admin)->get(route('admin.closings.index', ['month' => '2026-08']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/closings')
            ->where('month', '2026-08')
            ->where('isClosed', false)
            ->where('incompleteCount', 1)
            ->where('pendingCount', 0));
});

test('締めPOST→解除POSTのフロー', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->from(route('admin.closings.index'))
        ->post(route('admin.closings.close'), ['month' => '2026-08'])
        ->assertRedirect(route('admin.closings.index'))
        ->assertSessionHasNoErrors();

    expect(Closing::isMonthClosed('2026-08'))->toBeTrue();

    $this->actingAs($admin)
        ->post(route('admin.closings.reopen'), ['month' => '2026-08'])
        ->assertSessionHasNoErrors();

    expect(Closing::isMonthClosed('2026-08'))->toBeFalse();
});

test('締めPOST: ブロッカーがあれば日本語エラーで拒否される', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', null);

    $this->actingAs($admin)
        ->from(route('admin.closings.index'))
        ->post(route('admin.closings.close'), ['month' => '2026-08'])
        ->assertSessionHasErrors('closing');

    expect(session('errors')->first('closing'))
        ->toBe('退勤打刻のない勤務が残っているため締められません。修正申請で解消してください。');
});

test('CSV: BOM付きUTF-8で集計値が出力され、監査ログが残る', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '山田 太郎']);
    punchDay($user, '2026-08-25', '09:00', '18:15', [['12:00', '13:00']]); // 実労働495 OT15

    $response = $this->actingAs($admin)->get(route('admin.closings.csv', ['month' => '2026-08']));

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

    $content = $response->getContent();

    expect(str_starts_with($content, "\u{FEFF}"))->toBeTrue()
        ->and($content)->toContain('"社員ID","氏名"')
        ->and($content)->toContain('"山田 太郎"')
        ->and($content)->toContain('"495","480","15","0","0","0"')
        ->and(AuditLog::query()->where('action', 'csv.exported')->count())->toBe(1);
});

test('CSV: 管理者以外は403', function () {
    $manager = User::factory()->manager()->create();

    $this->actingAs($manager)->get(route('admin.closings.csv', ['month' => '2026-08']))
        ->assertForbidden();
});

test('month が不正なら現在月にフォールバックする', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get(route('admin.closings.index', ['month' => 'bogus']))
        ->assertInertia(fn (Assert $page) => $page->where('month', '2026-09'));
});
