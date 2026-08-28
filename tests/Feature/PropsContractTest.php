<?php

use App\Enums\CorrectionRequestStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Assignment;
use App\Models\Closing;
use App\Models\CorrectionRequest;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * サーバが送る props と、ページが宣言している TypeScript の型を突き合わせる (Issue #48)。
 *
 * Pest の assertInertia は props の名前と値を見るが TS の型は見ない。tsc は手書きの
 * 型を見るが、サーバが本当にそれを送るかは見ない。両方を通しても、コントローラ側の
 * 改名で画面に undefined が出る。
 *
 * ここでは実レスポンスの props を型注釈つきの TypeScript として書き出す。
 *   - このテスト        … サーバの props がコミット済みの生成物と一致すること
 *   - `tsc --noEmit`   … 生成物が各ページの Props 型を満たすこと
 * 2つを合わせて「サーバの props が TS の型を満たす」が守られる。
 *
 * 生成物はコミットする。形が変わったら PR の差分に出るようにするため。
 */
const GENERATED = 'tests/js/fixtures/props.generated.ts';

/**
 * 書き出す対象。ページの型名は import 名と同じにしている。
 *
 * @var array<string, array{module: string, type: string}>
 */
const PAGES = [
    'dashboard' => ['module' => '@/pages/dashboard', 'type' => 'DashboardProps'],
    // 前日の未退勤が残っている状態 (staleSessionDate が null にならない)
    'dashboardStale' => ['module' => '@/pages/dashboard', 'type' => 'DashboardProps'],
    'attendance' => ['module' => '@/pages/attendance', 'type' => 'AttendanceProps'],
    // 部下の勤怠を上長が見る経路 (member が null にならない)
    'memberAttendance' => ['module' => '@/pages/attendance', 'type' => 'AttendanceProps'],
    'corrections' => ['module' => '@/pages/corrections/index', 'type' => 'CorrectionsProps'],
    'correctionsCreate' => ['module' => '@/pages/corrections/create', 'type' => 'CreateProps'],
    'approvals' => ['module' => '@/pages/approvals/index', 'type' => 'ApprovalsProps'],
    'members' => ['module' => '@/pages/members/index', 'type' => 'MembersProps'],
    'alerts' => ['module' => '@/pages/alerts/index', 'type' => 'AlertsProps'],
    'closings' => ['module' => '@/pages/admin/closings', 'type' => 'ClosingsProps'],
    'users' => ['module' => '@/pages/admin/users', 'type' => 'UsersProps'],
    'assignments' => ['module' => '@/pages/admin/assignments', 'type' => 'AssignmentsProps'],
];

/**
 * 契約の対象外にしているページと、その理由。
 *
 * 認証・設定まわりは Laravel のスターターキット由来で、props はフレームワーク側が
 * 決めている。ここでは自分たちで props を組んでいる業務画面を対象にする。
 *
 * @var array<string, string>
 */
const UNCOVERED = [
    'welcome' => 'ランディングページ。固有の props を持たない',
    'auth/login' => 'スターターキット',
    'auth/confirm-password' => 'スターターキット',
    'auth/forgot-password' => 'スターターキット',
    'auth/reset-password' => 'スターターキット',
    'auth/two-factor-challenge' => 'スターターキット',
    'auth/verify-email' => 'スターターキット',
    'settings/appearance' => 'スターターキット',
    'settings/profile' => 'スターターキット',
    'settings/security' => 'スターターキット',
];

/**
 * 値を TypeScript のリテラルにする。
 *
 * オブジェクトは stdClass、配列はリストとして受け取る (json_decode の
 * assoc を使わない)。空の連想配列と空のリストを取り違えると、`Record<...>` の
 * prop が `[]` として書き出され、生成し直しても直らない型エラーになる。
 */
function tsLiteral(mixed $value, int $depth = 1): string
{
    $indent = str_repeat('    ', $depth);
    $closing = str_repeat('    ', $depth - 1);

    if ($value === null) {
        return 'null';
    }

    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }

    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }

    if (is_string($value)) {
        return tsString($value);
    }

    $isList = is_array($value);
    $entries = $isList ? $value : get_object_vars($value);

    if ($entries === []) {
        return $isList ? '[]' : '{}';
    }

    $lines = [];

    foreach ($entries as $key => $item) {
        $literal = tsLiteral($item, $depth + 1);
        $lines[] = $isList
            ? "{$indent}{$literal},"
            : "{$indent}".tsKey((string) $key).": {$literal},";
    }

    return ($isList ? "[\n" : "{\n").implode("\n", $lines)."\n{$closing}".($isList ? ']' : '}');
}

/**
 * 文字列を単引用符の TS リテラルにする。
 *
 * 改行系を落とすと「生成しただけで tsc が Unterminated string literal で落ちる」
 * 状態になる。textarea の入力は CRLF で届く (HTML 仕様) ので CR も対象。
 */
function tsString(string $value): string
{
    $escaped = strtr($value, [
        '\\' => '\\\\',
        "'" => "\\'",
        "\n" => '\n',
        "\r" => '\r',
        "\t" => '\t',
        "\u{2028}" => '\u2028',
        "\u{2029}" => '\u2029',
    ]);

    return "'{$escaped}'";
}

/** 最初に食い違った行を前後の文脈つきで返す (更新前に原因を読めるように) */
function firstDifference(string $committed, string $generated): string
{
    $before = explode("\n", $committed);
    $after = explode("\n", $generated);

    foreach ($after as $index => $line) {
        if (($before[$index] ?? null) === $line) {
            continue;
        }

        $from = max(0, $index - 3);
        $context = implode("\n", array_slice($after, $from, $index - $from));

        return 'はじめて食い違った行 ('.($index + 1)."行目):\n"
            .($context === '' ? '' : $context."\n")
            .'- コミット済み: '.($before[$index] ?? '(行がありません)')."\n"
            .'+ サーバの props: '.$line;
    }

    return '生成物のほうが短くなっています。';
}

/**
 * import 元からコンポーネント名を出す (`@/pages/alerts/index` → `alerts/index`)。
 *
 * @param  array{module: string, type: string}  $page
 */
function componentOf(array $page): string
{
    return Str::after($page['module'], '@/pages/');
}

/** 識別子として書けないキーだけ引用符でくくる */
function tsKey(string $key): string
{
    return preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $key) === 1 ? $key : "'{$key}'";
}

/**
 * 各画面が「意味のある状態」になるデータを作る。空配列を書き出しても
 * 入れ子の型は検査されないため、一覧はすべて1件以上入るようにしている。
 *
 * @return array{admin: User, manager: User, employee: User, absent: User}
 */
function propsScenario(): array
{
    // 入社日 (created_at) より前の営業日は打刻漏れの対象外 (ADR-0008)。
    // 全員を前月頭の入社にしないと、当月の漏れが1件も出ない
    $hired = ['created_at' => jst('2026-07-01 09:00')->utc()];

    // id は明示する。PostgreSQL のシーケンスはトランザクションのロールバックで
    // 戻らないため、id を DB 任せにすると生成物がテストの実行順で変わる
    // (SQLite は rowid を採番し直すので手元では気づけない)

    $admin = User::factory()->admin()->create([
        'id' => 101, 'name' => '佐藤 健一', 'email' => 'admin@punchlog.test', ...$hired,
    ]);
    $manager = User::factory()->manager()->create([
        'id' => 102, 'name' => '鈴木 美咲', 'email' => 'manager@punchlog.test', ...$hired,
    ]);
    $employee = User::factory()->managedBy($manager)->create([
        'id' => 103, 'name' => '田中 大輔', 'email' => 'employee@punchlog.test', ...$hired,
    ]);
    $overworked = User::factory()->managedBy($manager)->create([
        'id' => 104, 'name' => '伊藤 翔', 'email' => 'sho@punchlog.test', ...$hired,
    ]);
    $absent = User::factory()->managedBy($manager)->create([
        'id' => 105, 'name' => '渡辺 結衣', 'email' => 'yui@punchlog.test', ...$hired,
    ]);

    // 勤怠一覧・給与計算のもとになる通常の勤務 (客先常駐で残業あり)
    foreach (['08-03', '08-04', '08-05', '08-25'] as $day) {
        punchDay($employee, "2026-{$day}", '09:00', '19:00', [['12:00', '13:00']], 'client');
    }
    // 当日は勤務中 (打刻画面の state と履歴)
    punchDay($employee, '2026-08-26', '09:00', null);

    // 36協定の上限に触れる社員 (アラートの残業上限)
    foreach (range(3, 21) as $day) {
        $date = sprintf('2026-08-%02d', $day);

        if (! in_array(Carbon::parse($date)->dayOfWeek, [0, 6], true)) {
            punchDay($overworked, $date, '09:00', '22:00', [['12:00', '13:00']]);
        }
    }

    // 退勤打刻のない過去日 (アラートの未退勤)。打刻漏れは $absent が打刻ゼロで作る
    punchDay($absent, '2026-08-24', '09:00', null);

    // 精算幅つきの常駐アサイン (アラートの精算幅・アサイン管理)
    Assignment::factory()->create([
        'id' => 201,
        'user_id' => $employee->id,
        'client_name' => 'テック商事',
        'starts_on' => '2026-04-01',
        'ends_on' => null,
        'settlement_min_hours' => 140,
        'settlement_max_hours' => 180,
    ]);

    // 修正申請 (承認済みと承認待ちの両方を出す)
    CorrectionRequest::factory()->create([
        'id' => 301,
        'user_id' => $employee->id,
        'work_date' => '2026-08-05',
        'before_punches' => [
            ['type' => 'clock_in', 'punched_at' => '09:00', 'work_location' => 'office'],
            ['type' => 'clock_out', 'punched_at' => '18:00', 'work_location' => 'office'],
        ],
        'after_punches' => [
            ['type' => 'clock_in', 'punched_at' => '09:00', 'work_location' => 'office'],
            ['type' => 'clock_out', 'punched_at' => '20:00', 'work_location' => 'office'],
        ],
        'reason' => '障害対応で 20:00 まで作業しましたが、退勤打刻が定時のままでした。',
        'status' => CorrectionRequestStatus::Approved,
        'reviewed_by' => $manager->id,
        'reviewed_at' => jst('2026-08-06 10:00')->utc(),
        'review_comment' => '作業ログと一致することを確認しました。',
    ]);
    CorrectionRequest::factory()->create([
        'id' => 302,
        'user_id' => $employee->id,
        'work_date' => '2026-08-06',
        'before_punches' => [],
        'after_punches' => [
            ['type' => 'clock_in', 'punched_at' => '09:00', 'work_location' => 'client'],
            ['type' => 'clock_out', 'punched_at' => '18:00', 'work_location' => 'client'],
        ],
        'reason' => '客先で打刻を忘れました。入退館記録では 9:00 入館・18:00 退館です。',
        'status' => CorrectionRequestStatus::Pending,
    ]);

    // 締め済みの前月 (月次締め画面の closing)
    Closing::factory()->create([
        'id' => 401,
        'year_month' => '2026-07',
        'closed_by' => $admin->id,
        'closed_at' => jst('2026-08-01 10:00')->utc(),
    ]);

    return [
        'admin' => $admin,
        'manager' => $manager,
        'employee' => $employee,
        'absent' => $absent,
    ];
}

test('サーバの props はコミット済みの生成物と一致する', function () {
    Carbon::setTestNow(jst('2026-08-26 12:00'));
    [
        'admin' => $admin,
        'manager' => $manager,
        'employee' => $employee,
        'absent' => $absent,
    ] = propsScenario();

    $requests = [
        'dashboard' => [$employee, route('dashboard')],
        'dashboardStale' => [$absent, route('dashboard')],
        'attendance' => [$employee, route('attendance.index', ['month' => '2026-08'])],
        'memberAttendance' => [$manager, route('members.attendance', ['member' => $employee, 'month' => '2026-08'])],
        'corrections' => [$employee, route('corrections.index')],
        'correctionsCreate' => [$employee, route('corrections.create', ['date' => '2026-08-25'])],
        'approvals' => [$manager, route('approvals.index')],
        'members' => [$manager, route('members.index')],
        'alerts' => [$admin, route('alerts.index')],
        'closings' => [$admin, route('admin.closings.index', ['month' => '2026-07'])],
        'users' => [$admin, route('admin.users.index')],
        'assignments' => [$admin, route('admin.assignments.index')],
    ];

    // 共有 props (auth・errors など) はページの型が持たないので外す。
    // ミドルウェアから取るので、共有が増えてもここは直さなくてよい
    $shared = array_keys(app(HandleInertiaRequests::class)->share(request()));

    // 初期パスワードは登録直後の1回だけ載る。session に置いてから
    // 一覧を描くことで、IssuedCredential の形も型検査の対象にする
    session(['issuedCredential' => [
        'name' => '新入 太郎',
        'email' => 'newcomer@punchlog.test',
        'password' => 'temporary-password',
    ]]);

    $imports = [];
    $blocks = [];

    foreach (PAGES as $name => $definition) {
        [$actor, $url] = $requests[$name];
        $response = $this->actingAs($actor)->get($url);
        $response->assertOk();

        $page = $response->viewData('page');

        // ルートが別のコンポーネントを描くようになったら型の付け先も変わる。
        // module がそのままコンポーネント名になっているので、ここで固定する
        expect($page['component'])->toBe(componentOf($definition));

        // ブラウザが受け取る形に揃える (Collection や Arrayable を素の値にする)。
        // assoc を使わないのは、空の連想配列を [] と書き出さないため
        $props = json_decode(json_encode(Arr::except($page['props'], $shared)));
        $props = get_object_vars($props);
        ksort($props);
        $props = (object) $props;

        $imports[] = "import type { {$definition['type']} } from '{$definition['module']}';";
        $blocks[] = "export const {$name}: {$definition['type']} = ".tsLiteral($props).';';
    }

    // 同じ型を別の状態で2回書き出すページがあるので、import は重複を除く
    $imports = array_unique($imports);
    sort($imports);

    $generated = implode("\n", [
        '/* eslint-disable */',
        '// 自動生成 — 手で編集しない。',
        '// 更新: UPDATE_PROPS=1 php artisan test --filter=props',
        '//',
        '// 実レスポンスの props に型注釈を付けたもの。tsc がこの代入を検査するので、',
        '// サーバの props とページの Props 型がずれると型検査で落ちる。',
        '',
        implode("\n", $imports),
        '',
        implode("\n\n", $blocks),
        '',
    ]);

    $path = base_path(GENERATED);

    // 値を見ずに「設定されていれば更新」にすると、UPDATE_PROPS=0 を
    // 環境に残した人が気づかないまま生成物を書き換えてしまう
    if (filter_var(env('UPDATE_PROPS'), FILTER_VALIDATE_BOOL)) {
        file_put_contents($path, $generated);
    }

    expect(file_exists($path))->toBeTrue(GENERATED.' がありません');

    $committed = file_get_contents($path);

    if ($committed !== $generated) {
        $this->fail(
            'サーバの props が '.GENERATED." と一致しません。\n"
            ."props を変えたなら `UPDATE_PROPS=1 php artisan test --filter=props` で更新し、\n"
            ."差分を確認してからコミットしてください (型の追随漏れは tsc が拾います)。\n\n"
            .firstDifference($committed, $generated)
        );
    }
});

test('契約の対象は明示され、ページを足したら気づける', function () {
    // PAGES は手で並べたリストなので、増えたページが黙って対象外になりうる。
    // ファイルの一覧と突き合わせて、どちらかに書くことを強制する
    $files = collect(File::allFiles(resource_path('js/pages')))
        ->filter(fn ($file) => $file->getExtension() === 'tsx')
        ->map(fn ($file) => str_replace(
            [resource_path('js/pages').'/', '.tsx'],
            '',
            $file->getPathname(),
        ))
        ->sort()
        ->values();

    $declared = collect(PAGES)
        ->map(fn (array $page) => componentOf($page))
        ->merge(array_keys(UNCOVERED))
        ->unique()
        ->sort()
        ->values();

    expect($declared->all())->toBe(
        $files->all(),
        'ページを足したら PAGES か UNCOVERED のどちらかに書いてください。'
    );
});

test('生成器は TS として壊れないリテラルを書く', function () {
    // 生成物が壊れると tsc が Unterminated string literal で落ち、
    // 「生成し直しても直らない」状態になるため、書き出し側も固定する
    expect(tsLiteral([]))->toBe('[]')
        ->and(tsLiteral((object) []))->toBe('{}')
        ->and(tsString("改行\r\nと'引用符\\とタブ\t"))
        ->toBe("'改行\\r\\nと\\'引用符\\\\とタブ\\t'");
});
