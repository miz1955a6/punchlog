import { Head, router, usePage } from '@inertiajs/react';
import {
    Briefcase,
    Building2,
    Coffee,
    House,
    LogIn,
    LogOut,
    Play,
} from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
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
    stateLabels,
    workLocationLabels,
} from '@/lib/attendance';
import type {
    PunchRow,
    PunchType,
    WorkLocation,
    WorkSessionState,
} from '@/lib/attendance';
import { dashboard } from '@/routes';
import { store as punchStore } from '@/routes/punch';

export type DashboardProps = {
    state: WorkSessionState;
    workDate: string;
    punches: PunchRow[];
    staleSessionDate: string | null;
    defaultLocation: WorkLocation;
};

const stateStyles: Record<WorkSessionState, string> = {
    not_started: 'bg-muted text-muted-foreground',
    working: 'bg-primary text-primary-foreground',
    on_break: 'bg-amber-500/15 text-amber-800 dark:text-amber-400',
    finished: 'bg-muted text-muted-foreground',
};

const locationIcons: Record<WorkLocation, typeof Building2> = {
    office: Building2,
    client: Briefcase,
    remote: House,
};

export default function Dashboard({
    state,
    workDate,
    punches,
    staleSessionDate,
    defaultLocation,
}: DashboardProps) {
    const { errors } = usePage().props;
    const errorMessage = errors.punch ?? Object.values(errors)[0];
    const [location, setLocation] = useState<WorkLocation>(defaultLocation);
    const [confirmingClockOut, setConfirmingClockOut] = useState(false);
    const [processing, setProcessing] = useState(false);

    const punch = (type: PunchType, workLocation?: WorkLocation) => {
        setProcessing(true);
        router.post(
            punchStore().url,
            workLocation ? { type, work_location: workLocation } : { type },
            {
                preserveScroll: true,
                onFinish: () => {
                    setProcessing(false);
                    setConfirmingClockOut(false);
                },
            },
        );
    };

    return (
        <>
            <Head title="打刻" />
            <div className="mx-auto flex w-full max-w-xl flex-1 flex-col gap-4 p-4">
                <Card>
                    <CardHeader className="items-center text-center">
                        <p className="text-sm text-muted-foreground">
                            {formatMd(workDate)} の勤務
                        </p>
                        <CardTitle>
                            <span
                                className={`inline-block rounded-full px-6 py-2 text-2xl font-bold ${stateStyles[state]}`}
                                data-testid="current-state"
                            >
                                {stateLabels[state]}
                            </span>
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-4">
                        {errorMessage && (
                            <Alert variant="destructive">
                                <AlertDescription>
                                    {errorMessage}
                                </AlertDescription>
                            </Alert>
                        )}

                        {staleSessionDate && (
                            <Alert>
                                <AlertDescription>
                                    {formatMd(staleSessionDate)}{' '}
                                    の勤務が退勤打刻のないままです。新しい勤務日の出勤はここから行えます。前日分の退勤は修正申請で解消してください。
                                </AlertDescription>
                            </Alert>
                        )}

                        {state === 'not_started' && (
                            <div className="flex flex-col gap-3">
                                <Select
                                    value={location}
                                    onValueChange={(value) =>
                                        setLocation(value as WorkLocation)
                                    }
                                >
                                    <SelectTrigger aria-label="勤務場所">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {(
                                            Object.keys(
                                                workLocationLabels,
                                            ) as WorkLocation[]
                                        ).map((value) => {
                                            const Icon = locationIcons[value];

                                            return (
                                                <SelectItem
                                                    key={value}
                                                    value={value}
                                                >
                                                    <Icon className="size-4" />
                                                    {workLocationLabels[value]}
                                                </SelectItem>
                                            );
                                        })}
                                    </SelectContent>
                                </Select>
                                <Button
                                    size="lg"
                                    className="h-14 text-lg"
                                    disabled={processing}
                                    onClick={() => punch('clock_in', location)}
                                >
                                    <LogIn className="size-5" /> 出勤
                                </Button>
                            </div>
                        )}

                        {state === 'working' && (
                            <div className="grid grid-cols-2 gap-3">
                                <Button
                                    size="lg"
                                    variant="secondary"
                                    className="h-14 text-lg"
                                    disabled={processing}
                                    onClick={() => punch('break_start')}
                                >
                                    <Coffee className="size-5" /> 休憩開始
                                </Button>
                                <Button
                                    size="lg"
                                    className="h-14 text-lg"
                                    disabled={processing}
                                    onClick={() => setConfirmingClockOut(true)}
                                >
                                    <LogOut className="size-5" /> 退勤
                                </Button>
                            </div>
                        )}

                        {state === 'on_break' && (
                            <Button
                                size="lg"
                                className="h-14 text-lg"
                                disabled={processing}
                                onClick={() => punch('break_end')}
                            >
                                <Play className="size-5" /> 休憩終了
                            </Button>
                        )}

                        {state === 'finished' && (
                            <p className="text-center text-sm text-muted-foreground">
                                本日の勤務は終了しました。打刻の変更は修正申請から行えます。
                            </p>
                        )}
                    </CardContent>
                </Card>

                {punches.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                打刻履歴
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ul className="flex flex-col gap-2">
                                {punches.map((row, index) => (
                                    <li
                                        key={index}
                                        className="flex items-center justify-between text-sm"
                                    >
                                        <span className="flex items-center gap-2">
                                            <Badge variant="outline">
                                                {punchTypeLabels[row.type]}
                                            </Badge>
                                            {row.type === 'clock_in' && (
                                                <span className="text-muted-foreground">
                                                    {
                                                        workLocationLabels[
                                                            row.workLocation
                                                        ]
                                                    }
                                                </span>
                                            )}
                                        </span>
                                        <span className="font-mono tabular-nums">
                                            {row.time}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}
            </div>

            <Dialog
                open={confirmingClockOut}
                onOpenChange={setConfirmingClockOut}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>退勤しますか？</DialogTitle>
                        <DialogDescription>
                            退勤後の打刻変更は修正申請が必要になります。
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            variant="secondary"
                            onClick={() => setConfirmingClockOut(false)}
                        >
                            キャンセル
                        </Button>
                        <Button
                            disabled={processing}
                            onClick={() => punch('clock_out')}
                        >
                            退勤する
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: '打刻',
            href: dashboard(),
        },
    ],
};
