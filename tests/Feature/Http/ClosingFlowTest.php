<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-06 F-07 F-08
 */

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

test('締め/解除/CSVのPOSTは不正な month を422で拒否する(フォールバックしない)', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->post(route('admin.closings.close'), ['month' => '2026-13'])
        ->assertSessionHasErrors('month');
    $this->actingAs($admin)->post(route('admin.closings.close'), [])
        ->assertSessionHasErrors('month');
    $this->actingAs($admin)->post(route('admin.closings.reopen'), ['month' => 'bogus'])
        ->assertSessionHasErrors('month');
    $this->actingAs($admin)->get(route('admin.closings.csv').'?month[]=2026-08')
        ->assertSessionHasErrors('month');

    expect(Closing::query()->count())->toBe(0);
});

test('CSV: 丸め有効時は時間外・深夜のみ丸め、実労働は分のまま', function () {
    config()->set('attendance.rounding.mode', 'monthly_30min');
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', '18:45', [['12:00', '13:00']]); // 実労働525 OT45

    $content = $this->actingAs($admin)
        ->get(route('admin.closings.csv', ['month' => '2026-08']))
        ->getContent();

    // 実労働525(丸めなし)・法定内480・時間外45→60(切り上げ)
    expect($content)->toContain('"525","480","60","0","0"');
});

test('CSV: 60h超の列分割', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    // 平日15日×OT240=3600 + 1日 OT100 → 60h以内=3600 / 超=100
    $dates = [
        '2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06', '2026-08-07',
        '2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14',
        '2026-08-17', '2026-08-18', '2026-08-19', '2026-08-20', '2026-08-21',
    ];
    foreach ($dates as $date) {
        punchDay($user, $date, '09:00', '22:00', [['12:00', '13:00']]);
    }
    punchDay($user, '2026-08-24', '09:00', '19:40', [['12:00', '13:00']]); // OT100

    $content = $this->actingAs($admin)
        ->get(route('admin.closings.csv', ['month' => '2026-08']))
        ->getContent();

    expect($content)->toContain('"3600","100"');
});

test('CSV: 氏名のカンマ・引用符はエスケープされる', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['name' => '山田,"太"郎']);

    $content = $this->actingAs($admin)
        ->get(route('admin.closings.csv', ['month' => '2026-08']))
        ->getContent();

    expect($content)->toContain('"山田,""太""郎"');
});

test('CSV: 無効化ユーザーと打刻ゼロユーザーも行に含まれる (ADR-0009)', function () {
    $admin = User::factory()->admin()->create();
    $deactivated = User::factory()->deactivated()->create(['name' => '退職 花子']);
    User::factory()->create(['name' => '新入 次郎']);

    $content = $this->actingAs($admin)
        ->get(route('admin.closings.csv', ['month' => '2026-08']))
        ->getContent();

    expect($content)->toContain('"退職 花子"')
        ->and($content)->toContain('"新入 次郎"')
        ->and(substr_count($content, "\r\n"))->toBe(4); // ヘッダ+3ユーザー
});

test('CSV: 数式として評価され得る氏名にはアポストロフィが前置される', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['name' => '=HYPERLINK("http://evil","x")']);
    User::factory()->create(['name' => '+81マイナス']);

    $content = $this->actingAs($admin)
        ->get(route('admin.closings.csv', ['month' => '2026-08']))
        ->getContent();

    expect($content)->toContain('"\'=HYPERLINK(""http://evil"",""x"")"')
        ->and($content)->toContain('"\'+81マイナス"');
});
