<?php

/**
 * 対象の機能要件 (docs/requirements.md)。
 *
 * @requirement F-03 F-04
 */

use App\Models\CorrectionRequest;
use App\Models\Punch;
use App\Models\User;
use App\Services\CorrectionRequestService;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow(jst('2026-08-26 12:00'));
});

function submitFor(User $user, string $workDate = '2026-08-25'): CorrectionRequest
{
    return app(CorrectionRequestService::class)->submit($user, $workDate, [
        ['type' => 'clock_in', 'punched_at' => "{$workDate} 09:00", 'work_location' => 'office'],
        ['type' => 'clock_out', 'punched_at' => "{$workDate} 18:00", 'work_location' => 'office'],
    ], 'テスト申請');
}

test('申請一覧は自分の申請のみ返す', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    submitFor($user);
    submitFor($other);

    $this->actingAs($user)->get(route('corrections.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('corrections/index')
            ->has('requests', 1)
            ->where('requests.0.workDate', '2026-08-25')
            ->where('requests.0.status', 'pending'));
});

test('作成画面は現在の打刻をプリフィルする', function () {
    $user = User::factory()->create();
    punchDay($user, '2026-08-25', '09:00', null);

    $this->actingAs($user)->get(route('corrections.create', ['date' => '2026-08-25']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('corrections/create')
            ->where('workDate', '2026-08-25')
            ->has('current', 1)
            ->where('current.0.type', 'clock_in')
            ->where('current.0.punched_at', '2026-08-25 09:00'));
});

test('申請POSTで作成され一覧へリダイレクトされる', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('corrections.store'), [
        'work_date' => '2026-08-25',
        'reason' => '退勤打刻を忘れたため',
        'punches' => [
            ['type' => 'clock_in', 'punched_at' => '2026-08-25 09:00', 'work_location' => 'client'],
            ['type' => 'clock_out', 'punched_at' => '2026-08-25 18:00', 'work_location' => 'client'],
        ],
    ])->assertRedirect(route('corrections.index'));

    expect(CorrectionRequest::query()->count())->toBe(1);
});

test('申請POST: 理由は必須', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('corrections.store'), [
        'work_date' => '2026-08-25',
        'reason' => '',
        'punches' => [],
    ])->assertSessionHasErrors('reason');
});

test('申請POST: ドメイン違反は日本語メッセージで返る', function () {
    $user = User::factory()->create();
    submitFor($user);

    $this->actingAs($user)
        ->from(route('corrections.create'))
        ->post(route('corrections.store'), [
            'work_date' => '2026-08-25',
            'reason' => '2回目',
            'punches' => [
                ['type' => 'clock_in', 'punched_at' => '2026-08-25 10:00', 'work_location' => 'office'],
                ['type' => 'clock_out', 'punched_at' => '2026-08-25 19:00', 'work_location' => 'office'],
            ],
        ])->assertSessionHasErrors('correction');

    expect(session('errors')->first('correction'))
        ->toBe('この勤務日には承認待ちの申請がすでにあります。');
});

test('承認一覧: 上長は直属の部下の申請のみ見える', function () {
    $manager = User::factory()->manager()->create();
    $member = User::factory()->managedBy($manager)->create();
    $stranger = User::factory()->create();
    submitFor($member);
    submitFor($stranger);

    $this->actingAs($manager)->get(route('approvals.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('approvals/index')
            ->has('requests', 1)
            ->where('requests.0.userName', $member->name));
});

test('承認一覧: 管理者は自分以外の全申請が見え、自分の申請は除外される', function () {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create();
    submitFor($member);
    submitFor($admin, '2026-08-24');

    $this->actingAs($admin)->get(route('approvals.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('requests', 1)
            ->where('requests.0.userName', $member->name));
});

test('承認エンドポイント: 上長が部下の申請を承認できる', function () {
    $manager = User::factory()->manager()->create();
    $member = User::factory()->managedBy($manager)->create();
    $request = submitFor($member);

    $this->actingAs($manager)
        ->from(route('approvals.index'))
        ->post(route('approvals.approve', $request))
        ->assertRedirect(route('approvals.index'));

    expect(Punch::query()->count())->toBe(2);
});

test('承認エンドポイント: 部下でない申請は403', function () {
    $manager = User::factory()->manager()->create();
    $stranger = User::factory()->create();
    $request = submitFor($stranger);

    $this->actingAs($manager)->post(route('approvals.approve', $request))->assertForbidden();
});

test('承認エンドポイント: 一般社員は403', function () {
    $employee = User::factory()->create();
    $other = User::factory()->create();
    $request = submitFor($other);

    $this->actingAs($employee)->post(route('approvals.approve', $request))->assertForbidden();
});

test('承認エンドポイント: 自分の申請は管理者でも403(自己承認の禁止)', function () {
    $admin = User::factory()->admin()->create();
    $request = submitFor($admin);

    $this->actingAs($admin)->post(route('approvals.approve', $request))->assertForbidden();
});

test('差戻しエンドポイント: コメント必須で差戻しできる', function () {
    $manager = User::factory()->manager()->create();
    $member = User::factory()->managedBy($manager)->create();
    $request = submitFor($member);

    $this->actingAs($manager)->post(route('approvals.reject', $request), ['comment' => ''])
        ->assertSessionHasErrors('comment');

    $this->actingAs($manager)->post(route('approvals.reject', $request), ['comment' => '時刻を確認'])
        ->assertSessionHasNoErrors();

    expect($request->refresh()->status->value)->toBe('rejected');
});

test('承認一覧: 一般社員は403', function () {
    $employee = User::factory()->create();

    $this->actingAs($employee)->get(route('approvals.index'))->assertForbidden();
});

test('上長変更後は新上長のみが承認できる (ADR-0009)', function () {
    $managerA = User::factory()->manager()->create();
    $managerB = User::factory()->manager()->create();
    $member = User::factory()->managedBy($managerA)->create();
    $request = submitFor($member);

    $member->forceFill(['manager_id' => $managerB->id])->save();

    $this->actingAs($managerA)->post(route('approvals.approve', $request))->assertForbidden();
    $this->actingAs($managerB)->post(route('approvals.approve', $request))
        ->assertSessionHasNoErrors();
});

test('作成画面: 実在しない日付は今日にフォールバックする', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('corrections.create', ['date' => '2026-99-99']))
        ->assertInertia(fn (Assert $page) => $page->where('workDate', '2026-08-26'));
});

test('申請POST: 打刻は20行まで', function () {
    $user = User::factory()->create();
    $punches = [];
    for ($i = 0; $i < 21; $i++) {
        $punches[] = ['type' => 'clock_in', 'punched_at' => '2026-08-25 09:00', 'work_location' => 'office'];
    }

    $this->actingAs($user)->post(route('corrections.store'), [
        'work_date' => '2026-08-25',
        'reason' => '理由',
        'punches' => $punches,
    ])->assertSessionHasErrors('punches');
});

test('申請POST: 秒付きの時刻形式は拒否される', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('corrections.store'), [
        'work_date' => '2026-08-25',
        'reason' => '理由',
        'punches' => [
            ['type' => 'clock_in', 'punched_at' => '2026-08-25 09:00:30', 'work_location' => 'office'],
        ],
    ])->assertSessionHasErrors('punches.0.punched_at');
});
