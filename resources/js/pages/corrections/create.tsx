import { Head, router, usePage } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    formatMd,
    punchTypeLabels,
    workLocationLabels,
} from '@/lib/attendance';
import type {
    CorrectionPunchItem,
    PunchType,
    WorkLocation,
} from '@/lib/attendance';
import {
    create as correctionsCreate,
    index as correctionsIndex,
    store as correctionsStore,
} from '@/routes/corrections';

export type CreateProps = {
    workDate: string;
    current: CorrectionPunchItem[];
};

type Row = {
    type: PunchType;
    datetime: string; // datetime-local 形式 (YYYY-MM-DDTHH:mm)
    workLocation: WorkLocation;
};

const toLocal = (punchedAt: string): string => punchedAt.replace(' ', 'T');
const toServer = (datetime: string): string => datetime.replace('T', ' ');

export default function CorrectionCreate({ workDate, current }: CreateProps) {
    const { errors } = usePage().props;
    const [rows, setRows] = useState<Row[]>(
        current.length > 0
            ? current.map((item) => ({
                  type: item.type,
                  datetime: toLocal(item.punched_at),
                  workLocation: item.work_location,
              }))
            : [
                  {
                      type: 'clock_in',
                      datetime: `${workDate}T09:00`,
                      workLocation: 'office',
                  },
                  {
                      type: 'clock_out',
                      datetime: `${workDate}T18:00`,
                      workLocation: 'office',
                  },
              ],
    );
    const [location, setLocation] = useState<WorkLocation>(
        current[0]?.work_location ?? 'office',
    );
    const [reason, setReason] = useState('');
    const [processing, setProcessing] = useState(false);

    const firstErrorKey = Object.keys(errors)[0];
    // バリデーションの内部キー (punches.0.punched_at 等) はそのまま出さない
    const errorMessage =
        errors.correction ??
        (firstErrorKey?.startsWith('punches')
            ? '打刻行の入力内容を確認してください(時刻が空になっていないか、形式が正しいか)。'
            : Object.values(errors)[0]);

    const updateRow = (index: number, patch: Partial<Row>) => {
        setRows((prev) =>
            prev.map((row, i) => (i === index ? { ...row, ...patch } : row)),
        );
    };

    const submit = () => {
        setProcessing(true);
        router.post(
            correctionsStore().url,
            {
                work_date: workDate,
                reason,
                punches: rows.map((row) => ({
                    type: row.type,
                    punched_at: toServer(row.datetime),
                    work_location: row.workLocation,
                })),
            },
            { onFinish: () => setProcessing(false) },
        );
    };

    return (
        <>
            <Head title={`修正申請 ${formatMd(workDate)}`} />
            <div className="mx-auto flex w-full max-w-2xl flex-1 flex-col gap-4 p-4">
                <div className="flex items-center justify-between">
                    <h1 className="text-xl font-semibold">
                        {formatMd(workDate)} の修正申請
                    </h1>
                    <Input
                        type="date"
                        className="w-fit"
                        value={workDate}
                        aria-label="対象勤務日"
                        onChange={(event) =>
                            router.get(
                                correctionsCreate({
                                    query: { date: event.target.value },
                                }),
                            )
                        }
                    />
                </div>

                {errorMessage && (
                    <Alert variant="destructive">
                        <AlertDescription>{errorMessage}</AlertDescription>
                    </Alert>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            修正後の打刻
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-3">
                        {rows.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                打刻なし(この勤務日の打刻をすべて削除する申請になります)
                            </p>
                        )}
                        {rows.map((row, index) => (
                            <div
                                key={index}
                                className="flex items-center gap-2"
                            >
                                <Select
                                    value={row.type}
                                    onValueChange={(value) =>
                                        updateRow(index, {
                                            type: value as PunchType,
                                        })
                                    }
                                >
                                    <SelectTrigger
                                        className="w-36"
                                        aria-label="打刻種別"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {(
                                            Object.keys(
                                                punchTypeLabels,
                                            ) as PunchType[]
                                        ).map((value) => (
                                            <SelectItem
                                                key={value}
                                                value={value}
                                            >
                                                {punchTypeLabels[value]}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <Input
                                    type="datetime-local"
                                    value={row.datetime}
                                    aria-label="打刻時刻"
                                    onChange={(event) =>
                                        updateRow(index, {
                                            datetime: event.target.value,
                                        })
                                    }
                                />
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    aria-label="この行を削除"
                                    onClick={() =>
                                        setRows((prev) =>
                                            prev.filter((_, i) => i !== index),
                                        )
                                    }
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        ))}
                        <Button
                            variant="outline"
                            className="w-fit"
                            onClick={() =>
                                setRows((prev) => [
                                    ...prev,
                                    {
                                        type: 'break_start',
                                        datetime: `${workDate}T12:00`,
                                        workLocation: location,
                                    },
                                ])
                            }
                        >
                            <Plus className="size-4" /> 行を追加
                        </Button>

                        <div className="flex flex-col gap-2">
                            <Label>勤務場所(全行に適用)</Label>
                            <Select
                                value={location}
                                onValueChange={(value) => {
                                    setLocation(value as WorkLocation);
                                    setRows((prev) =>
                                        prev.map((row) => ({
                                            ...row,
                                            workLocation: value as WorkLocation,
                                        })),
                                    );
                                }}
                            >
                                <SelectTrigger
                                    className="w-40"
                                    aria-label="勤務場所"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {(
                                        Object.keys(
                                            workLocationLabels,
                                        ) as WorkLocation[]
                                    ).map((value) => (
                                        <SelectItem key={value} value={value}>
                                            {workLocationLabels[value]}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="flex flex-col gap-2">
                            <Label htmlFor="reason">申請理由(必須)</Label>
                            <textarea
                                id="reason"
                                value={reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                                rows={3}
                                className="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                placeholder="例: 退勤打刻を忘れたため"
                            />
                        </div>

                        <Button
                            size="lg"
                            disabled={processing || reason.trim() === ''}
                            onClick={submit}
                        >
                            申請する
                        </Button>
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

CorrectionCreate.layout = {
    breadcrumbs: [
        {
            title: '修正申請',
            href: correctionsIndex(),
        },
        {
            title: '新規作成',
            href: correctionsCreate(),
        },
    ],
};
