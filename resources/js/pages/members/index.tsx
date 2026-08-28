import { Head, Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent } from '@/components/ui/card';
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
};

type MembersProps = {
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
                <div>
                    <h1 className="text-xl font-semibold">メンバー</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        勤怠を閲覧できるメンバーです。上長は直属の部下、管理者は全社員が対象です。
                    </p>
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
                                        <span className="flex flex-col gap-1">
                                            <span className="flex items-center gap-2">
                                                <span className="font-medium">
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
                                            </span>
                                            <span className="text-sm text-muted-foreground">
                                                {roleLabels[member.role]}
                                                {member.managerName &&
                                                    ` / 上長: ${member.managerName}`}
                                            </span>
                                        </span>
                                        <ChevronRight className="size-4 text-muted-foreground" />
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
