import { Head, Link, setLayoutProps } from '@inertiajs/react';
import { MonthNav } from '@/components/month-nav';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    formatMd,
    minutesToHmm,
    monthTitle,
    workLocationLabels,
} from '@/lib/attendance';
import type { AttendanceDay, AttendanceTotals } from '@/lib/attendance';
import { index as attendanceIndex } from '@/routes/attendance';
import { create as correctionsCreate } from '@/routes/corrections';
import {
    attendance as membersAttendance,
    index as membersIndex,
} from '@/routes/members';

type Member = {
    id: number;
    name: string;
    active: boolean;
};

export type AttendanceProps = {
    month: string;
    prevMonth: string;
    nextMonth: string;
    days: AttendanceDay[];
    totals: AttendanceTotals;
    /** メンバーの勤怠を見ているときだけ入る。自分の勤怠では null */
    member: Member | null;
};

function rowClass(day: AttendanceDay): string {
    if (day.weekday === 0 || day.weekday === 6) {
        return 'bg-muted/50';
    }

    return '';
}

export default function Attendance({
    month,
    prevMonth,
    nextMonth,
    days,
    totals,
    member,
}: AttendanceProps) {
    // 画面を共用しているため、パンくずは表示中の対象に合わせて差し替える
    // (固定にするとメンバーの勤怠なのに「勤怠」= 自分の勤怠へ戻ってしまう)
    setLayoutProps({
        breadcrumbs: member
            ? [
                  { title: 'メンバー', href: membersIndex() },
                  {
                      title: member.name,
                      href: membersAttendance({ member: member.id }),
                  },
              ]
            : [{ title: '勤怠', href: attendanceIndex() }],
    });

    // 月移動のリンク先は「自分の勤怠」と「メンバーの勤怠」で変わる
    const monthHref = (target: string) =>
        member
            ? membersAttendance(
                  { member: member.id },
                  { query: { month: target } },
              )
            : attendanceIndex({ query: { month: target } });

    return (
        <>
            <Head
                title={
                    member
                        ? `${member.name} の勤怠 ${monthTitle(month)}`
                        : `勤怠 ${monthTitle(month)}`
                }
            />
            <div className="flex flex-1 flex-col gap-4 p-4">
                <div className="flex items-center justify-between">
                    <h1 className="flex items-center gap-2 text-xl font-semibold">
                        {member && (
                            <>
                                {member.name}
                                {!member.active && (
                                    <Badge variant="secondary">無効</Badge>
                                )}
                                <span className="text-muted-foreground">/</span>
                            </>
                        )}
                        {monthTitle(month)} の勤怠
                    </h1>
                    <MonthNav
                        prevHref={monthHref(prevMonth)}
                        nextHref={monthHref(nextMonth)}
                    />
                </div>

                {totals.incompleteCount > 0 && (
                    <Badge variant="destructive" className="w-fit">
                        退勤打刻のない勤務が {totals.incompleteCount} 件あります
                        {member ? '' : '(修正申請で解消してください)'}
                    </Badge>
                )}

                <Card>
                    <CardContent className="overflow-x-auto p-0">
                        <table className="w-full min-w-[640px] text-sm">
                            <thead>
                                <tr className="border-b text-left text-muted-foreground">
                                    <th className="px-4 py-2 font-medium">
                                        日付
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        場所
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium">
                                        出勤
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium">
                                        退勤
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium">
                                        休憩
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium">
                                        実労働
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium">
                                        時間外
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium">
                                        深夜
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {days.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={8}
                                            className="px-4 py-8 text-center text-muted-foreground"
                                        >
                                            この月の打刻はありません
                                        </td>
                                    </tr>
                                )}
                                {days.map((day) => (
                                    <tr
                                        key={day.date}
                                        className={`border-b last:border-b-0 ${rowClass(day)}`}
                                    >
                                        <td className="px-4 py-2 whitespace-nowrap">
                                            {formatMd(day.date)}
                                        </td>
                                        <td className="px-4 py-2">
                                            <Badge variant="outline">
                                                {
                                                    workLocationLabels[
                                                        day.workLocation
                                                    ]
                                                }
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-2 text-right font-mono tabular-nums">
                                            {day.clockIn ?? '—'}
                                        </td>
                                        <td className="px-4 py-2 text-right font-mono tabular-nums">
                                            {day.incomplete ? (
                                                member ? (
                                                    <Badge variant="destructive">
                                                        退勤なし
                                                    </Badge>
                                                ) : (
                                                    <Link
                                                        href={correctionsCreate(
                                                            {
                                                                query: {
                                                                    date: day.date,
                                                                },
                                                            },
                                                        )}
                                                    >
                                                        <Badge variant="destructive">
                                                            退勤なし → 修正申請
                                                        </Badge>
                                                    </Link>
                                                )
                                            ) : (
                                                (day.clockOut ?? '—')
                                            )}
                                        </td>
                                        <td className="px-4 py-2 text-right font-mono tabular-nums">
                                            {day.incomplete
                                                ? '—'
                                                : minutesToHmm(
                                                      day.breakMinutes,
                                                  )}
                                        </td>
                                        <td className="px-4 py-2 text-right font-mono tabular-nums">
                                            {day.incomplete
                                                ? '—'
                                                : minutesToHmm(
                                                      day.actualMinutes,
                                                  )}
                                        </td>
                                        <td className="px-4 py-2 text-right font-mono tabular-nums">
                                            {day.incomplete
                                                ? '—'
                                                : minutesToHmm(
                                                      day.overtimeMinutes,
                                                  )}
                                        </td>
                                        <td className="px-4 py-2 text-right font-mono tabular-nums">
                                            {day.incomplete
                                                ? '—'
                                                : minutesToHmm(
                                                      day.nightMinutes,
                                                  )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="border-t bg-muted/30 font-medium">
                                    <td className="px-4 py-2" colSpan={4}>
                                        月計
                                    </td>
                                    <td className="px-4 py-2 text-right font-mono tabular-nums" />
                                    <td className="px-4 py-2 text-right font-mono tabular-nums">
                                        {minutesToHmm(totals.actualMinutes)}
                                    </td>
                                    <td className="px-4 py-2 text-right font-mono tabular-nums">
                                        {minutesToHmm(totals.overtimeMinutes)}
                                    </td>
                                    <td className="px-4 py-2 text-right font-mono tabular-nums">
                                        {minutesToHmm(totals.nightMinutes)}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </CardContent>
                </Card>

                <Card className="sm:max-w-sm">
                    <CardHeader>
                        <CardTitle className="text-base">内訳</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid grid-cols-2 gap-y-1 text-sm">
                            <dt className="text-muted-foreground">法定内</dt>
                            <dd className="text-right font-mono tabular-nums">
                                {minutesToHmm(totals.statutoryMinutes)}
                            </dd>
                            <dt className="text-muted-foreground">
                                時間外(60h以内)
                            </dt>
                            <dd className="text-right font-mono tabular-nums">
                                {minutesToHmm(
                                    totals.overtimeMinutes -
                                        totals.overtimeOverSixtyMinutes,
                                )}
                            </dd>
                            <dt className="text-muted-foreground">
                                時間外(60h超・50%)
                            </dt>
                            <dd className="text-right font-mono tabular-nums">
                                {minutesToHmm(totals.overtimeOverSixtyMinutes)}
                            </dd>
                            <dt className="text-muted-foreground">深夜</dt>
                            <dd className="text-right font-mono tabular-nums">
                                {minutesToHmm(totals.nightMinutes)}
                            </dd>
                        </dl>
                    </CardContent>
                </Card>
            </div>
        </>
    );
}
