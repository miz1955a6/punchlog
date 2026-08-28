import { Head, Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent } from '@/components/ui/card';
import { minutesToHmm, monthTitle } from '@/lib/attendance';
import {
    attendance as membersAttendance,
    index as membersIndex,
} from '@/routes/members';

type Role = 'employee' | 'manager' | 'admin';

type MemberRow = {
    id: number;
    name: string;
    role: Role;
    managerName: string | null;
    active: boolean;
    self: boolean;
    actualMinutes: number;
    overtimeMinutes: number;
    incompleteCount: number;
};

export type MembersProps = {
    month: string;
    members: MemberRow[];
};

const roleLabels: Record<Role, string> = {
    employee: '一般社員',
    manager: '上長',
    admin: '管理者',
};

export default function Members({ month, members }: MembersProps) {
    return (
        <>
            <Head title="メンバー" />
            <div className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-4 p-4">
                <div className="flex items-baseline justify-between">
                    <h1 className="text-xl font-semibold">メンバー</h1>
                    <span className="text-sm text-muted-foreground">
                        {monthTitle(month)} の実績
                    </span>
                </div>

                <Card>
                    <CardContent className="p-0">
                        <ul className="divide-y">
                            {members.map((member) => (
                                <li key={member.id}>
                                    <Link
                                        href={membersAttendance(
                                            { member: member.id },
                                            { query: { month } },
                                        )}
                                        className="flex items-center justify-between gap-2 px-4 py-3 hover:bg-muted/50"
                                    >
                                        <span className="flex min-w-0 flex-col gap-1">
                                            <span className="flex items-center gap-2">
                                                <span className="truncate font-medium">
                                                    {member.name}
                                                </span>
                                                {member.self && (
                                                    <Badge variant="outline">
                                                        自分
                                                    </Badge>
                                                )}
                                                {!member.active && (
                                                    <Badge variant="secondary">
                                                        無効
                                                    </Badge>
                                                )}
                                                {member.incompleteCount > 0 && (
                                                    // 勤務中の当日も含むため警告色にはしない。
                                                    // 対応が必要な未退勤はアラート画面が出す
                                                    <Badge variant="secondary">
                                                        未確定{' '}
                                                        {member.incompleteCount}
                                                        日
                                                    </Badge>
                                                )}
                                            </span>
                                            <span className="text-sm text-muted-foreground">
                                                {roleLabels[member.role]}
                                                {member.managerName &&
                                                    ` / 上長: ${member.managerName}`}
                                            </span>
                                        </span>
                                        <span className="flex items-center gap-6">
                                            <span className="flex w-16 flex-col items-end">
                                                <span className="font-mono text-sm tabular-nums">
                                                    {minutesToHmm(
                                                        member.actualMinutes,
                                                    )}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    実労働
                                                </span>
                                            </span>
                                            <span className="flex w-16 flex-col items-end">
                                                <span className="font-mono text-sm tabular-nums">
                                                    {minutesToHmm(
                                                        member.overtimeMinutes,
                                                    )}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    時間外
                                                </span>
                                            </span>
                                            <ChevronRight className="size-4 text-muted-foreground" />
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

Members.layout = {
    breadcrumbs: [
        {
            title: 'メンバー',
            href: membersIndex(),
        },
    ],
};
