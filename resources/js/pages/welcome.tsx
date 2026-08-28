import { Head, Link, usePage } from '@inertiajs/react';
import {
    CalendarClock,
    ClipboardCheck,
    Database,
    FileSpreadsheet,
    Github,
    Lock,
    Scale,
    ShieldCheck,
    TriangleAlert,
} from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { dashboard, login } from '@/routes';
import type { User } from '@/types/auth';

const REPOSITORY_URL = 'https://github.com/miz1955a6/punchlog';
const DOCS_URL = `${REPOSITORY_URL}/tree/main/docs`;

const features = [
    {
        icon: CalendarClock,
        title: '打刻と月次勤怠',
        body: '出勤・退勤・休憩を状態機械で管理し、日跨ぎ勤務・深夜労働・法定内外を自動で集計する。押せる打刻だけを出すため、順序の誤りが起きない。',
    },
    {
        icon: ClipboardCheck,
        title: '修正申請と承認',
        body: '打刻は直接編集させず、申請 → 上長承認を経て反映する。承認時は対象勤務日の打刻を全置換し、楽観ロックで競合を弾く。',
    },
    {
        icon: Lock,
        title: '月次締めと給与CSV',
        body: '承認待ちの申請と退勤打刻のない勤務が残っていると締められない。締め済みの月は打刻・申請・承認をすべて拒否する。',
    },
    {
        icon: TriangleAlert,
        title: 'アラート',
        body: '打刻漏れ・未退勤・36協定の上限接近を、打刻からの導出値だけで検知する。専用テーブルも通知基盤も持たない。',
    },
    {
        icon: FileSpreadsheet,
        title: '客先常駐(SES)対応',
        body: '常駐先アサインと精算幅を登録し、客先提出用の月次勤務表CSVを出力する。稼働見込みが精算幅を外れそうな社員を検知する。',
    },
    {
        icon: ShieldCheck,
        title: '権限と監査ログ',
        body: '一般社員・上長・管理者で閲覧範囲と操作を分ける。契約情報や締めの変更は「誰がいつ何を」を監査ログに残す。',
    },
];

const decisions = [
    {
        icon: Database,
        title: '打刻イベントを唯一の事実とする',
        body: '勤怠は打刻からの導出値で、集計結果は保存しない。修正申請の承認も「集計値の書き換え」ではなく「打刻の全置換」として実装する。集計仕様が変わっても過去データが矛盾しない。',
    },
    {
        icon: CalendarClock,
        title: 'UTC 保存・JST 判定',
        body: '打刻時刻は UTC で保存し、勤務日と深夜帯(22-5時)は JST の暦時刻で判定する。日跨ぎ勤務は出勤日の勤務日に属する。',
    },
    {
        icon: Scale,
        title: '労働基準法を設計に落とす',
        body: '法定内外は日8時間・週40時間の順で判定し、週の超過は日次に配賦する。給与用の丸めは月次合計への30分単位(昭63.3.14基発150号)のみを許可し、日次の切り捨ては実装しない。',
    },
    {
        icon: FileSpreadsheet,
        title: '二重管理を「導出の二重化」で解く',
        body: '給与用の月次集計と請求用のアサイン別稼働を、同じ打刻からの2つのビューとして出す。社員に二重入力はさせない。',
    },
];

const accounts = [
    {
        role: '一般社員',
        email: 'employee@punchlog.test',
        note: '勤務中の打刻画面・常駐先つきの月次勤怠',
    },
    {
        role: '上長',
        email: 'manager@punchlog.test',
        note: '承認待ちの修正申請・直属の部下のみのアラート',
    },
    {
        role: '管理者',
        email: 'admin@punchlog.test',
        note: '全社員のアラート・月次締め・アサイン管理',
    },
];

const stack = [
    'Laravel 13',
    'PHP 8.5',
    'Inertia.js 3',
    'React 19',
    'TypeScript',
    'Tailwind 4',
    'shadcn/ui',
    'PostgreSQL',
    'Pest 5',
    'PHPStan level 8',
];

// width / height は実寸。遅延読み込みで下のセクションが跳ねないように必ず持たせる
const screenshots = [
    {
        src: '/screenshots/dashboard.jpg',
        width: 1412,
        height: 840,
        alt: '打刻画面。現在の状態と押せる打刻ボタンだけを表示している',
        caption: '打刻 — 状態機械が許す打刻だけを出す',
    },
    {
        src: '/screenshots/attendance.jpg',
        width: 1412,
        height: 840,
        alt: '月次勤怠画面。日別の実労働・時間外・深夜が並ぶ表',
        caption: '月次勤怠 — 実労働・時間外・深夜を H:mm で表示',
    },
    {
        src: '/screenshots/alerts.jpg',
        width: 1556,
        height: 784,
        alt: 'アラート画面。未退勤・打刻漏れ・残業上限・精算幅の4区分',
        caption: 'アラート — 打刻からの導出値だけで検知する',
    },
    {
        src: '/screenshots/approvals.jpg',
        width: 1467,
        height: 838,
        alt: '承認画面。変更前と変更後の打刻を並べて表示している',
        caption: '承認 — 変更前後の差分を並べて判断する',
    },
];

function Section({
    title,
    description,
    children,
}: {
    title: string;
    description?: string;
    children: React.ReactNode;
}) {
    return (
        <section className="mx-auto w-full max-w-5xl px-6 py-12">
            <h2 className="text-xl font-semibold">{title}</h2>
            {description && (
                <p className="mt-2 text-sm text-muted-foreground">
                    {description}
                </p>
            )}
            <div className="mt-6">{children}</div>
        </section>
    );
}

export default function Welcome() {
    // 未ログインでも開ける唯一の画面なので、共有プロップの auth.user は null になる
    // (types/auth.ts の Auth は認証後の画面向けに非 null で定義されている)
    const { auth } = usePage<{ auth: { user: User | null } }>().props;

    return (
        <>
            <Head title="勤怠管理アプリ" />

            <div className="min-h-screen bg-background text-foreground">
                <header className="sticky top-0 z-10 border-b bg-background/80 backdrop-blur">
                    <div className="mx-auto flex w-full max-w-5xl items-center justify-between gap-4 px-6 py-3">
                        <span className="flex items-center gap-2 font-semibold">
                            <AppLogoIcon className="size-5 fill-current" />
                            PunchLog
                        </span>
                        <nav className="flex items-center gap-2">
                            <Button variant="ghost" size="sm" asChild>
                                <a
                                    href={REPOSITORY_URL}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    <Github className="size-4" />
                                    GitHub
                                </a>
                            </Button>
                            <Button size="sm" asChild>
                                <Link href={auth.user ? dashboard() : login()}>
                                    {auth.user
                                        ? 'ダッシュボードへ'
                                        : 'ログイン'}
                                </Link>
                            </Button>
                        </nav>
                    </div>
                </header>

                <main>
                    <section className="mx-auto w-full max-w-5xl px-6 pt-16 pb-12">
                        <Badge variant="outline">ポートフォリオ作品</Badge>
                        <h1 className="mt-4 text-3xl font-semibold tracking-tight sm:text-4xl">
                            打刻から月次締めまで、
                            <br className="hidden sm:inline" />
                            勤怠の「正しさ」を設計した業務アプリ
                        </h1>
                        <p className="mt-4 max-w-2xl text-muted-foreground">
                            中小企業向けの勤怠管理アプリです。多機能さではなく、日跨ぎ勤務・深夜労働・丸め処理・締め後の変更禁止といった
                            勤怠ドメインの複雑さと、申請 →
                            承認の状態遷移・権限・監査可能性を正面から扱うことを目的にしています。
                        </p>
                        <div className="mt-8 flex flex-wrap gap-3">
                            <Button asChild>
                                <Link href={auth.user ? dashboard() : login()}>
                                    デモを見る
                                </Link>
                            </Button>
                            <Button variant="outline" asChild>
                                <a
                                    href={DOCS_URL}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    <Github className="size-4" />
                                    設計ドキュメントを読む
                                </a>
                            </Button>
                        </div>
                    </section>

                    <Section
                        title="デモアカウント"
                        description="ロールごとに見える範囲と操作が変わります。パスワードはいずれも password です。"
                    >
                        <div className="grid gap-4 sm:grid-cols-3">
                            {accounts.map((account) => (
                                <Card key={account.email}>
                                    <CardHeader>
                                        <CardTitle className="text-base">
                                            {account.role}
                                        </CardTitle>
                                    </CardHeader>
                                    <CardContent className="flex flex-col gap-2">
                                        <code className="rounded bg-muted px-2 py-1 font-mono text-xs break-all">
                                            {account.email}
                                        </code>
                                        <p className="text-sm text-muted-foreground">
                                            {account.note}
                                        </p>
                                    </CardContent>
                                </Card>
                            ))}
                        </div>
                        <p className="mt-4 text-xs text-muted-foreground">
                            公開デモのため、データは誰でも変更できます。自己登録は開放しておらず、アカウントは管理者がユーザー管理画面から発行します。
                        </p>
                    </Section>

                    <Section title="画面">
                        <div className="grid gap-6 sm:grid-cols-2">
                            {screenshots.map((shot) => (
                                <figure key={shot.src} className="space-y-2">
                                    <img
                                        src={shot.src}
                                        alt={shot.alt}
                                        width={shot.width}
                                        height={shot.height}
                                        loading="lazy"
                                        className="h-auto w-full rounded-lg border"
                                    />
                                    <figcaption className="text-sm text-muted-foreground">
                                        {shot.caption}
                                    </figcaption>
                                </figure>
                            ))}
                        </div>
                    </Section>

                    <Section title="機能">
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {features.map((feature) => (
                                <Card key={feature.title}>
                                    <CardHeader>
                                        <CardTitle className="flex items-center gap-2 text-base">
                                            <feature.icon className="size-4 text-muted-foreground" />
                                            {feature.title}
                                        </CardTitle>
                                    </CardHeader>
                                    <CardContent className="text-sm text-muted-foreground">
                                        {feature.body}
                                    </CardContent>
                                </Card>
                            ))}
                        </div>
                    </Section>

                    <Section
                        title="設計の要点"
                        description="判断の理由はリポジトリの ADR(設計判断記録)に残しています。"
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            {decisions.map((decision) => (
                                <Card key={decision.title}>
                                    <CardHeader>
                                        <CardTitle className="flex items-center gap-2 text-base">
                                            <decision.icon className="size-4 text-muted-foreground" />
                                            {decision.title}
                                        </CardTitle>
                                    </CardHeader>
                                    <CardContent className="text-sm text-muted-foreground">
                                        {decision.body}
                                    </CardContent>
                                </Card>
                            ))}
                        </div>
                    </Section>

                    <Section
                        title="技術スタックと品質ゲート"
                        description="すべてのコミットが Pint・PHPStan level 8・Pest・ESLint・Prettier・tsc を通過しています。CI は SQLite と PostgreSQL の2ジョブで回し、DB 制約そのものも検証します。"
                    >
                        <div className="flex flex-wrap gap-2">
                            {stack.map((item) => (
                                <Badge key={item} variant="secondary">
                                    {item}
                                </Badge>
                            ))}
                        </div>
                    </Section>
                </main>

                <footer className="border-t">
                    <div className="mx-auto flex w-full max-w-5xl flex-wrap items-center justify-between gap-2 px-6 py-6 text-sm text-muted-foreground">
                        <span>PunchLog — 勤怠管理アプリ(ポートフォリオ)</span>
                        <a
                            href={REPOSITORY_URL}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="underline underline-offset-4"
                        >
                            github.com/miz1955a6/punchlog
                        </a>
                    </div>
                </footer>
            </div>
        </>
    );
}
