import { Head, Link, usePage } from '@inertiajs/react';
import { Github } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { dashboard, login } from '@/routes';
import type { User } from '@/types/auth';

const REPOSITORY_URL = 'https://github.com/miz1955a6/punchlog';
const DOCS_URL = `${REPOSITORY_URL}/tree/main/docs`;

/** スクリーンショットの実寸。遅延読み込みでレイアウトを跳ねさせないために渡す */
const SHOT_WIDTH = 1467;
const SHOT_HEIGHT = 838;

/**
 * 画面が主役。何ができるかは実画面と短い説明で示し、機能カードは並べない。
 */
const screens = [
    {
        src: '/screenshots/dashboard.jpg',
        alt: '打刻画面。現在の状態と押せる打刻ボタンだけを表示している',
        title: '打刻',
        body: '状態機械が許す打刻だけを出す。出勤前の退勤や二重出勤は、ボタン自体が現れないので起こらない。',
    },
    {
        src: '/screenshots/attendance.jpg',
        alt: '月次勤怠画面。日別の実労働・時間外・深夜が並ぶ表',
        title: '月次勤怠',
        body: '日跨ぎ勤務・深夜労働・法定内外を打刻から導出する。丸めは通達準拠のものだけを設定で許可する。',
    },
    {
        src: '/screenshots/approvals.jpg',
        alt: '承認画面。変更前と変更後の打刻を並べて表示している',
        title: '承認',
        body: '打刻は直接編集させない。申請の変更前後を並べ、承認時に対象日の打刻を全置換する。',
    },
    {
        src: '/screenshots/alerts.jpg',
        alt: 'アラート画面。要対応と監視に分かれた区分',
        title: 'アラート',
        body: '給与計算までに潰す「要対応」と、傾向を見る「監視」を分ける。専用テーブルを持たず打刻から導く。',
    },
    {
        src: '/screenshots/closings.jpg',
        alt: '月次締め画面。締めのブロッカーと給与CSVの導線',
        title: '月次締め',
        body: '承認待ちや退勤打刻のない勤務が残っていると締められない。締めた月は打刻も承認も受け付けない。',
    },
    {
        src: '/screenshots/assignments.jpg',
        alt: 'アサイン管理画面。常駐先と精算幅の一覧',
        title: '常駐先アサイン',
        body: '同じ打刻から、給与用の集計と客先提出用の勤務表を別々に導く。社員に二重入力はさせない。',
    },
];

const decisions = [
    {
        title: '打刻イベントを唯一の事実とする',
        body: '勤怠は打刻からの導出値で、集計結果は保存しない。修正申請の承認も「集計値の書き換え」ではなく「打刻の全置換」として実装している。集計仕様が変わっても過去データが矛盾しない。',
    },
    {
        title: 'UTC 保存・JST 判定',
        body: '打刻時刻は UTC で保存し、勤務日と深夜帯(22-5時)は JST の暦時刻で判定する。日跨ぎ勤務は出勤日の勤務日に属する。',
    },
    {
        title: '労働基準法を設計に落とす',
        body: '法定内外は日8時間・週40時間の順で判定し、週の超過は日次に配賦する。給与用の丸めは月次合計への30分単位(昭63.3.14基発150号)のみを許可し、日次の切り捨ては実装しない。',
    },
    {
        title: '二重管理を「導出の二重化」で解く',
        body: '給与用の月次集計と請求用のアサイン別稼働を、同じ打刻からの2つのビューとして出す。客先による承認は偽装請負の論点に触れるため意図的に作らない。',
    },
];

const accounts = [
    [
        '一般社員',
        'employee@punchlog.test',
        '勤務中の打刻画面・常駐先つきの月次勤怠',
    ],
    [
        '上長',
        'manager@punchlog.test',
        '承認待ちの修正申請・直属の部下のアラート',
    ],
    [
        '管理者',
        'admin@punchlog.test',
        '全社員のアラート・月次締め・ユーザー管理',
    ],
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

function Section({
    title,
    children,
}: {
    title: string;
    children: React.ReactNode;
}) {
    return (
        <section className="mx-auto w-full max-w-4xl px-6 py-14">
            <h2 className="mb-8 border-b pb-3 text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                {title}
            </h2>
            {children}
        </section>
    );
}

export default function Welcome() {
    // 未ログインでも開ける唯一の画面なので、共有プロップの auth.user は null になる
    // (types/auth.ts の Auth は認証後の画面向けに非 null で定義されている)
    const { auth } = usePage<{ auth: { user: User | null } }>().props;
    const entryHref = auth.user ? dashboard() : login();

    return (
        <>
            <Head title="勤怠管理アプリ" />

            <div className="min-h-screen bg-background text-foreground">
                <header className="sticky top-0 z-10 border-b bg-background/80 backdrop-blur">
                    <div className="mx-auto flex w-full max-w-4xl items-center justify-between gap-4 px-6 py-3">
                        <span className="flex items-center gap-2 font-semibold">
                            <AppLogoIcon className="size-5 text-primary" />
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
                                <Link href={entryHref}>
                                    {auth.user
                                        ? 'ダッシュボードへ'
                                        : 'ログイン'}
                                </Link>
                            </Button>
                        </nav>
                    </div>
                </header>

                <main>
                    <section className="mx-auto w-full max-w-4xl px-6 pt-20 pb-10">
                        <h1 className="max-w-3xl text-3xl leading-tight font-semibold tracking-tight sm:text-[2.6rem]">
                            打刻から月次締めまで、
                            <br className="hidden sm:inline" />
                            勤怠の「正しさ」を設計した業務アプリ
                        </h1>
                        <p className="mt-5 max-w-2xl text-muted-foreground">
                            日跨ぎ勤務・深夜労働・丸め処理・締め後の変更禁止といった勤怠ドメインの複雑さと、申請
                            →
                            承認の状態遷移・権限・監査可能性を正面から扱うことを目的にした、中小企業向けの勤怠管理アプリです。
                        </p>
                        <div className="mt-8 flex flex-wrap items-center gap-3">
                            <Button asChild>
                                <Link href={entryHref}>デモを見る</Link>
                            </Button>
                            <Button variant="outline" asChild>
                                <a
                                    href={DOCS_URL}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    設計ドキュメント
                                </a>
                            </Button>
                            <span className="text-sm text-muted-foreground">
                                ポートフォリオ作品
                            </span>
                        </div>
                    </section>

                    <Section title="画面">
                        <div className="flex flex-col gap-14">
                            {screens.map((screen) => (
                                <figure key={screen.src}>
                                    <img
                                        src={screen.src}
                                        alt={screen.alt}
                                        width={SHOT_WIDTH}
                                        height={SHOT_HEIGHT}
                                        loading="lazy"
                                        className="h-auto w-full rounded-lg border"
                                    />
                                    <figcaption className="mt-4 flex flex-col gap-1 sm:flex-row sm:gap-6">
                                        <span className="w-40 shrink-0 font-medium">
                                            {screen.title}
                                        </span>
                                        <span className="text-sm text-muted-foreground">
                                            {screen.body}
                                        </span>
                                    </figcaption>
                                </figure>
                            ))}
                        </div>
                    </Section>

                    <Section title="設計の要点">
                        <dl className="flex flex-col gap-8">
                            {decisions.map((decision) => (
                                <div
                                    key={decision.title}
                                    className="border-l-2 border-primary/40 pl-5"
                                >
                                    <dt className="font-medium">
                                        {decision.title}
                                    </dt>
                                    <dd className="mt-2 text-sm text-muted-foreground">
                                        {decision.body}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        <p className="mt-8 text-sm text-muted-foreground">
                            判断の理由は ADR(設計判断記録)に残しています。
                            <a
                                href={DOCS_URL}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="ml-1 underline underline-offset-4"
                            >
                                docs/
                            </a>
                        </p>
                    </Section>

                    <Section title="デモアカウント">
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[520px] text-sm">
                                <tbody className="divide-y">
                                    {accounts.map(([role, email, note]) => (
                                        <tr key={email}>
                                            <td className="py-3 pr-4 whitespace-nowrap">
                                                {role}
                                            </td>
                                            <td className="py-3 pr-4 font-mono text-xs whitespace-nowrap">
                                                {email}
                                            </td>
                                            <td className="py-3 text-muted-foreground">
                                                {note}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <p className="mt-4 text-xs text-muted-foreground">
                            パスワードはいずれも password
                            です。公開デモのためデータは誰でも変更できます。自己登録は開放しておらず、アカウントは管理者が発行します。
                        </p>
                    </Section>

                    <Section title="技術スタックと品質">
                        <div className="flex flex-wrap gap-2">
                            {stack.map((item) => (
                                <Badge key={item} variant="secondary">
                                    {item}
                                </Badge>
                            ))}
                        </div>
                        <p className="mt-6 text-sm text-muted-foreground">
                            すべてのコミットが Pint・PHPStan level
                            8・Pest・ESLint・Prettier・tsc を通過しています。CI
                            は SQLite と PostgreSQL
                            の2ジョブで回し、部分一意インデックスや EXCLUDE
                            制約といった DB 制約そのものも検証します。
                        </p>
                    </Section>
                </main>

                <footer className="border-t">
                    <div className="mx-auto flex w-full max-w-4xl flex-wrap items-center justify-between gap-2 px-6 py-8 text-sm text-muted-foreground">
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
