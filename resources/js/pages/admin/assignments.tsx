import { Head, router, usePage } from '@inertiajs/react';
import { Download, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatMd } from '@/lib/attendance';
import {
    index as assignmentsIndex,
    report as assignmentsReport,
    store as assignmentsStore,
    update as assignmentsUpdate,
} from '@/routes/admin/assignments';

type AssignmentRow = {
    id: number;
    clientName: string;
    startsOn: string;
    endsOn: string | null;
    settlementMinHours: number | null;
    settlementMaxHours: number | null;
};

type UserRow = {
    id: number;
    name: string;
    assignments: AssignmentRow[];
};

type AssignmentsProps = {
    users: UserRow[];
    currentMonth: string;
};

type FormState = {
    userId: string;
    clientName: string;
    startsOn: string;
    endsOn: string;
    minHours: string;
    maxHours: string;
};

const emptyForm = (month: string): FormState => ({
    userId: '',
    clientName: '',
    startsOn: `${month}-01`,
    endsOn: '',
    minHours: '',
    maxHours: '',
});

export default function Assignments({ users, currentMonth }: AssignmentsProps) {
    const { errors } = usePage().props;
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<AssignmentRow | null>(null);
    const [form, setForm] = useState<FormState>(emptyForm(currentMonth));
    const [processing, setProcessing] = useState(false);
    // ダイアログ内で出すエラー。ページの errors は次のリクエストまで残るため、
    // 開き直したときに前回の失敗が再表示されないよう自前で持つ。
    const [formError, setFormError] = useState<string | null>(null);
    // 勤務表を客先に出すのは月末〜翌月初なので、当月固定にはしない
    const [reportMonth, setReportMonth] = useState(currentMonth);

    const patch = (changes: Partial<FormState>) =>
        setForm((prev) => ({ ...prev, ...changes }));

    const showError = (received: Record<string, string>) =>
        setFormError(
            received.assignment ??
                Object.values(received)[0] ??
                '保存できませんでした。',
        );

    const closeDialog = () => {
        setCreating(false);
        setEditing(null);
        setFormError(null);
    };

    const submitCreate = () => {
        setProcessing(true);
        setFormError(null);
        router.post(
            assignmentsStore().url,
            {
                user_id: Number(form.userId),
                client_name: form.clientName,
                starts_on: form.startsOn,
                ends_on: form.endsOn || null,
                settlement_min_hours:
                    form.minHours === '' ? null : Number(form.minHours),
                settlement_max_hours:
                    form.maxHours === '' ? null : Number(form.maxHours),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setCreating(false);
                    setFormError(null);
                    setForm(emptyForm(currentMonth));
                },
                onError: showError,
                onFinish: () => setProcessing(false),
            },
        );
    };

    const submitUpdate = () => {
        if (!editing) {
            return;
        }

        setProcessing(true);
        setFormError(null);
        router.patch(
            assignmentsUpdate({ assignment: editing.id }).url,
            {
                client_name: form.clientName,
                ends_on: form.endsOn || null,
                settlement_min_hours:
                    form.minHours === '' ? null : Number(form.minHours),
                settlement_max_hours:
                    form.maxHours === '' ? null : Number(form.maxHours),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setEditing(null);
                    setFormError(null);
                },
                onError: showError,
                onFinish: () => setProcessing(false),
            },
        );
    };

    // 常駐者を主役にする。アサインのない社員をカードで並べると、
    // 見たい情報 (期間と精算幅) が空カードに埋もれる
    const assigned = users.filter((user) => user.assignments.length > 0);
    const inHouse = users.filter((user) => user.assignments.length === 0);

    const startEditing = (assignment: AssignmentRow) => {
        setFormError(null);
        setForm({
            userId: '',
            clientName: assignment.clientName,
            startsOn: assignment.startsOn,
            endsOn: assignment.endsOn ?? '',
            minHours: assignment.settlementMinHours?.toString() ?? '',
            maxHours: assignment.settlementMaxHours?.toString() ?? '',
        });
        setEditing(assignment);
    };

    return (
        <>
            <Head title="アサイン管理" />
            <div className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-4 p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h1 className="text-xl font-semibold">アサイン管理</h1>
                    <div className="flex items-center gap-2">
                        <Label
                            htmlFor="report-month"
                            className="text-sm text-muted-foreground"
                        >
                            勤務表の対象月
                        </Label>
                        <Input
                            id="report-month"
                            type="month"
                            className="w-40"
                            value={reportMonth}
                            onChange={(event) =>
                                setReportMonth(event.target.value)
                            }
                        />
                        <Button
                            onClick={() => {
                                setForm(emptyForm(currentMonth));
                                setFormError(null);
                                setCreating(true);
                            }}
                        >
                            <Plus className="size-4" /> 新規アサイン
                        </Button>
                    </div>
                </div>

                {errors.month && (
                    <Alert variant="destructive">
                        <AlertDescription>{errors.month}</AlertDescription>
                    </Alert>
                )}

                {assigned.map((user) => (
                    <Card key={user.id}>
                        <CardHeader>
                            <CardTitle className="text-base">
                                {user.name}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            {user.assignments.length === 0 ? null : (
                                <ul className="flex flex-col gap-2 text-sm">
                                    {user.assignments.map((assignment) => (
                                        <li
                                            key={assignment.id}
                                            className="flex flex-wrap items-center justify-between gap-2"
                                        >
                                            <span className="flex items-center gap-3">
                                                <Badge
                                                    variant={
                                                        assignment.endsOn ===
                                                        null
                                                            ? 'default'
                                                            : 'secondary'
                                                    }
                                                >
                                                    {assignment.clientName}
                                                </Badge>
                                                <span className="font-mono text-xs text-muted-foreground tabular-nums">
                                                    {formatMd(
                                                        assignment.startsOn,
                                                    )}
                                                    {' 〜 '}
                                                    {assignment.endsOn
                                                        ? formatMd(
                                                              assignment.endsOn,
                                                          )
                                                        : '継続中'}
                                                </span>
                                                {assignment.settlementMinHours !==
                                                    null &&
                                                    assignment.settlementMaxHours !==
                                                        null && (
                                                        <span className="font-mono text-xs text-muted-foreground tabular-nums">
                                                            精算{' '}
                                                            {
                                                                assignment.settlementMinHours
                                                            }
                                                            〜
                                                            {
                                                                assignment.settlementMaxHours
                                                            }
                                                            h
                                                        </span>
                                                    )}
                                            </span>
                                            <span className="flex items-center gap-1">
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label="編集"
                                                    onClick={() =>
                                                        startEditing(assignment)
                                                    }
                                                >
                                                    <Pencil className="size-4" />
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <a
                                                        href={
                                                            assignmentsReport(
                                                                {
                                                                    assignment:
                                                                        assignment.id,
                                                                },
                                                                {
                                                                    query: {
                                                                        month: reportMonth,
                                                                    },
                                                                },
                                                            ).url
                                                        }
                                                    >
                                                        <Download className="size-4" />{' '}
                                                        勤務表
                                                    </a>
                                                </Button>
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </CardContent>
                    </Card>
                ))}

                {inHouse.length > 0 && (
                    // 常駐していない社員はカードで場所を取らせず、1行にまとめる
                    <p className="text-sm text-muted-foreground">
                        社内勤務(アサインなし):{' '}
                        {inHouse.map((user) => user.name).join('、')}
                    </p>
                )}
            </div>

            <Dialog
                open={creating || editing !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        closeDialog();
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {editing ? 'アサインを編集' : '新規アサイン'}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="flex flex-col gap-3">
                        {formError && (
                            <Alert variant="destructive">
                                <AlertDescription>{formError}</AlertDescription>
                            </Alert>
                        )}
                        {creating && (
                            <div className="flex flex-col gap-2">
                                <Label>社員</Label>
                                <Select
                                    value={form.userId}
                                    onValueChange={(value) =>
                                        patch({ userId: value })
                                    }
                                >
                                    <SelectTrigger aria-label="社員">
                                        <SelectValue placeholder="選択してください" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {users.map((user) => (
                                            <SelectItem
                                                key={user.id}
                                                value={String(user.id)}
                                            >
                                                {user.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        )}
                        <div className="flex flex-col gap-2">
                            <Label htmlFor="client-name">常駐先名</Label>
                            <Input
                                id="client-name"
                                value={form.clientName}
                                onChange={(event) =>
                                    patch({ clientName: event.target.value })
                                }
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="flex flex-col gap-2">
                                <Label htmlFor="starts-on">開始日</Label>
                                <Input
                                    id="starts-on"
                                    type="date"
                                    value={form.startsOn}
                                    disabled={editing !== null}
                                    onChange={(event) =>
                                        patch({ startsOn: event.target.value })
                                    }
                                />
                            </div>
                            <div className="flex flex-col gap-2">
                                <Label htmlFor="ends-on">
                                    終了日(空欄=継続中)
                                </Label>
                                <Input
                                    id="ends-on"
                                    type="date"
                                    value={form.endsOn}
                                    onChange={(event) =>
                                        patch({ endsOn: event.target.value })
                                    }
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="flex flex-col gap-2">
                                <Label htmlFor="min-hours">
                                    精算下限(時間)
                                </Label>
                                <Input
                                    id="min-hours"
                                    type="number"
                                    value={form.minHours}
                                    onChange={(event) =>
                                        patch({ minHours: event.target.value })
                                    }
                                />
                            </div>
                            <div className="flex flex-col gap-2">
                                <Label htmlFor="max-hours">
                                    精算上限(時間)
                                </Label>
                                <Input
                                    id="max-hours"
                                    type="number"
                                    value={form.maxHours}
                                    onChange={(event) =>
                                        patch({ maxHours: event.target.value })
                                    }
                                />
                            </div>
                        </div>
                    </div>
                    <DialogFooter>
                        <Button variant="secondary" onClick={closeDialog}>
                            キャンセル
                        </Button>
                        <Button
                            disabled={
                                processing ||
                                (creating && form.userId === '') ||
                                form.clientName.trim() === ''
                            }
                            onClick={editing ? submitUpdate : submitCreate}
                        >
                            {editing ? '保存する' : '登録する'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

Assignments.layout = {
    breadcrumbs: [
        {
            title: 'アサイン管理',
            href: assignmentsIndex(),
        },
    ],
};
