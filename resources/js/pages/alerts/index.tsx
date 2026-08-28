import { Head, Link } from '@inertiajs/react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMd, minutesToHmm } from '@/lib/attendance';
import { index as alertsIndex } from '@/routes/alerts';
import { attendance as membersAttendance } from '@/routes/members';

type AlertsProps = {
    missing: { userId: number; userName: string; dates: string[] }[];
    incomplete: { userId: number; userName: string; workDate: string }[];
    overtime: {
        userId: number;
        userName: string;
        overtimeMinutes: number;
        limitMinutes: number;
        level: 'caution' | 'warning';
    }[];
    settlement: {
        userId: number;
        userName: string;
        clientName: string;
        actualMinutes: number;
        projectedMinutes: number | null;
        minMinutes: number | null;
        maxMinutes: number | null;
        status: 'ok' | 'below' | 'above';
    }[];
    /** 営業日が確定できず一部の集計を停止しているときの説明 */
    calendarError: string | null;
};

const levelStyles = {
    caution: 'bg-amber-500/15 text-amber-600 dark:text-amber-400',
    warning: 'bg-red-500/15 text-red-600 dark:text-red-400',
} as const;

const settlementLabels = {
    ok: '想定内',
    below: '下限割れ見込み',
    above: '上限超え見込み',
} as const;

/** 対象社員の勤怠へ遷移する。month はアラートが指している月に合わせる */
function MemberLink({
    userId,
    name,
    month,
}: {
    userId: number;
    name: string;
    month?: string;
}) {
    return (
        <Link
            href={membersAttendance(
                { member: userId },
                month ? { query: { month } } : undefined,
            )}
            className="underline decoration-muted-foreground/40 underline-offset-4 hover:decoration-current"
        >
            {name}
        </Link>
    );
}

const settlementStyles = {
    ok: 'bg-muted text-muted-foreground',
    below: 'bg-red-500/15 text-red-600 dark:text-red-400',
    above: 'bg-amber-500/15 text-amber-600 dark:text-amber-400',
} as const;

function Section({
    title,
    empty,
    children,
    count,
    alertCount = count,
}: {
    title: string;
    empty: string;
    count: number;
    /** バッジに出す要対応件数。既定は表示件数と同じ */
    alertCount?: number;
    children: React.ReactNode;
}) {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">
                    {title}
                    {alertCount > 0 && (
                        <Badge variant="destructive" className="ml-2">
                            {alertCount}
                        </Badge>
                    )}
                </CardTitle>
            </CardHeader>
            <CardContent>
                {count === 0 ? (
                    <p className="text-sm text-muted-foreground">{empty}</p>
                ) : (
                    children
                )}
            </CardContent>
        </Card>
    );
}

export default function Alerts({
    missing,
    incomplete,
    overtime,
    settlement,
    calendarError,
}: AlertsProps) {
    return (
        <>
            <Head title="アラート" />
            <div className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-4 p-4">
                <h1 className="text-xl font-semibold">アラート</h1>

                {calendarError && (
                    <Alert variant="destructive">
                        <AlertDescription>{calendarError}</AlertDescription>
                    </Alert>
                )}

                <Section
                    title="未退勤の勤務"
                    empty="未退勤の勤務はありません"
                    count={incomplete.length}
                >
                    <ul className="flex flex-col gap-2 text-sm">
                        {incomplete.map((row, index) => (
                            <li
                                key={index}
                                className="flex items-center justify-between"
                            >
                                <MemberLink
                                    userId={row.userId}
                                    name={row.userName}
                                    month={row.workDate.slice(0, 7)}
                                />
                                <span className="flex items-center gap-2">
                                    <span className="font-mono tabular-nums">
                                        {formatMd(row.workDate)}
                                    </span>
                                    <Badge variant="destructive">
                                        退勤打刻なし
                                    </Badge>
                                </span>
                            </li>
                        ))}
                    </ul>
                </Section>

                <Section
                    title="打刻漏れ(当月の営業日)"
                    empty="打刻漏れはありません"
                    count={missing.length}
                >
                    <ul className="flex flex-col gap-2 text-sm">
                        {missing.map((row, index) => (
                            <li key={index} className="flex flex-col gap-1">
                                <MemberLink
                                    userId={row.userId}
                                    name={row.userName}
                                    // 未締めの前月が先頭に来るため、最新の欠落日の月へ送る
                                    month={row.dates[
                                        row.dates.length - 1
                                    ]?.slice(0, 7)}
                                />
                                <span className="text-muted-foreground">
                                    {row.dates
                                        .map((date) => formatMd(date))
                                        .join('、')}
                                </span>
                            </li>
                        ))}
                    </ul>
                </Section>

                <Section
                    title="残業上限ウォッチ(36協定・月45時間)"
                    empty="上限接近中の社員はいません"
                    count={overtime.length}
                >
                    <ul className="flex flex-col gap-2 text-sm">
                        {overtime.map((row, index) => (
                            <li
                                key={index}
                                className="flex items-center justify-between"
                            >
                                <MemberLink
                                    userId={row.userId}
                                    name={row.userName}
                                />
                                <span className="flex items-center gap-2">
                                    <span className="font-mono tabular-nums">
                                        {minutesToHmm(row.overtimeMinutes)} /{' '}
                                        {minutesToHmm(row.limitMinutes)}
                                    </span>
                                    <Badge className={levelStyles[row.level]}>
                                        {row.level === 'warning'
                                            ? '上限超過'
                                            : '上限接近'}
                                    </Badge>
                                </span>
                            </li>
                        ))}
                    </ul>
                </Section>

                <Section
                    title="精算幅ウォッチ(当月見込み)"
                    empty="精算幅つきのアサインはありません"
                    count={settlement.length}
                    alertCount={
                        settlement.filter((row) => row.status !== 'ok').length
                    }
                >
                    <ul className="flex flex-col gap-2 text-sm">
                        {settlement.map((row, index) => (
                            <li
                                key={index}
                                className="flex items-center justify-between gap-2"
                            >
                                <span>
                                    <MemberLink
                                        userId={row.userId}
                                        name={row.userName}
                                    />
                                    <span className="ml-1 text-muted-foreground">
                                        ({row.clientName})
                                    </span>
                                </span>
                                <span className="flex items-center gap-2">
                                    <span className="font-mono text-xs text-muted-foreground tabular-nums">
                                        実績 {minutesToHmm(row.actualMinutes)} /
                                        見込み{' '}
                                        {row.projectedMinutes !== null
                                            ? minutesToHmm(row.projectedMinutes)
                                            : '—'}{' '}
                                        / 幅{' '}
                                        {row.minMinutes !== null
                                            ? minutesToHmm(row.minMinutes)
                                            : '—'}
                                        〜
                                        {row.maxMinutes !== null
                                            ? minutesToHmm(row.maxMinutes)
                                            : '—'}
                                    </span>
                                    <Badge
                                        className={settlementStyles[row.status]}
                                    >
                                        {settlementLabels[row.status]}
                                    </Badge>
                                </span>
                            </li>
                        ))}
                    </ul>
                </Section>
            </div>
        </>
    );
}

Alerts.layout = {
    breadcrumbs: [
        {
            title: 'アラート',
            href: alertsIndex(),
        },
    ],
};
