import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ChevronLeft,
    ChevronRight,
    Download,
    Lock,
    LockOpen,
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
    close as closingsClose,
    csv as closingsCsv,
    index as closingsIndex,
    reopen as closingsReopen,
} from '@/routes/admin/closings';

type ClosingsProps = {
    month: string;
    prevMonth: string;
    nextMonth: string;
    isClosed: boolean;
    closing: { closedAt: string; closedBy: string | null } | null;
    pendingCount: number;
    incompleteCount: number;
};

function monthTitle(month: string): string {
    const [year, m] = month.split('-');

    return `${year}年${Number(m)}月`;
}

export default function Closings({
    month,
    prevMonth,
    nextMonth,
    isClosed,
    closing,
    pendingCount,
    incompleteCount,
}: ClosingsProps) {
    const { errors } = usePage().props;
    const [confirming, setConfirming] = useState<'close' | 'reopen' | null>(
        null,
    );
    const [processing, setProcessing] = useState(false);

    const blocked = pendingCount > 0 || incompleteCount > 0;

    const act = (action: 'close' | 'reopen') => {
        setProcessing(true);
        router.post(
            (action === 'close' ? closingsClose() : closingsReopen()).url,
            { month },
            {
                preserveScroll: true,
                onSuccess: () => setConfirming(null),
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <>
            <Head title={`月次締め ${monthTitle(month)}`} />
            <div className="mx-auto flex w-full max-w-2xl flex-1 flex-col gap-4 p-4">
                <div className="flex items-center justify-between">
                    <h1 className="text-xl font-semibold">
                        {monthTitle(month)} の締め
                    </h1>
                    <div className="flex items-center gap-2">
                        <Button
                            variant="outline"
                            size="icon"
                            asChild
                            aria-label="前の月"
                        >
                            <Link
                                href={closingsIndex({
                                    query: { month: prevMonth },
                                })}
                            >
                                <ChevronLeft className="size-4" />
                            </Link>
                        </Button>
                        <Button
                            variant="outline"
                            size="icon"
                            asChild
                            aria-label="次の月"
                        >
                            <Link
                                href={closingsIndex({
                                    query: { month: nextMonth },
                                })}
                            >
                                <ChevronRight className="size-4" />
                            </Link>
                        </Button>
                    </div>
                </div>

                {errors.closing && (
                    <Alert variant="destructive">
                        <AlertDescription>{errors.closing}</AlertDescription>
                    </Alert>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            {isClosed ? (
                                <>
                                    <Lock className="size-4" />
                                    締め済み
                                </>
                            ) : (
                                <>
                                    <LockOpen className="size-4" />
                                    未締め
                                </>
                            )}
                        </CardTitle>
                        {isClosed && closing && (
                            <p className="text-sm text-muted-foreground">
                                {closing.closedAt} に {closing.closedBy ?? '—'}{' '}
                                が締めました
                            </p>
                        )}
                    </CardHeader>
                    <CardContent className="flex flex-col gap-4">
                        {!isClosed && (
                            <div className="flex flex-col gap-2">
                                {pendingCount > 0 && (
                                    <Badge
                                        variant="destructive"
                                        className="w-fit"
                                    >
                                        承認待ちの修正申請が {pendingCount}{' '}
                                        件あります
                                    </Badge>
                                )}
                                {incompleteCount > 0 && (
                                    <Badge
                                        variant="destructive"
                                        className="w-fit"
                                    >
                                        退勤打刻のない勤務が {incompleteCount}{' '}
                                        件あります
                                    </Badge>
                                )}
                                {!blocked && (
                                    <p className="text-sm text-muted-foreground">
                                        締めの前提条件を満たしています。締め後はこの月への打刻・修正申請ができなくなります。
                                    </p>
                                )}
                            </div>
                        )}

                        <div className="flex gap-2">
                            {isClosed ? (
                                <Button
                                    variant="outline"
                                    disabled={processing}
                                    onClick={() => setConfirming('reopen')}
                                >
                                    <LockOpen className="size-4" />{' '}
                                    締めを解除する
                                </Button>
                            ) : (
                                <Button
                                    disabled={processing || blocked}
                                    onClick={() => setConfirming('close')}
                                >
                                    <Lock className="size-4" /> この月を締める
                                </Button>
                            )}
                            <Button variant="secondary" asChild>
                                <a href={closingsCsv({ query: { month } }).url}>
                                    <Download className="size-4" />{' '}
                                    給与CSVダウンロード
                                </a>
                            </Button>
                        </div>
                    </CardContent>
                </Card>
            </div>

            <Dialog
                open={confirming !== null}
                onOpenChange={(open) => !open && setConfirming(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {confirming === 'close'
                                ? `${monthTitle(month)} を締めますか？`
                                : '締めを解除しますか？'}
                        </DialogTitle>
                        <DialogDescription>
                            {confirming === 'close'
                                ? '締め後はこの月への打刻・修正申請の承認ができなくなります。'
                                : '解除するとこの月の勤怠が再び変更可能になります。操作は監査ログに記録されます。'}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            variant="secondary"
                            onClick={() => setConfirming(null)}
                        >
                            キャンセル
                        </Button>
                        <Button
                            disabled={processing}
                            onClick={() => confirming && act(confirming)}
                        >
                            {confirming === 'close' ? '締める' : '解除する'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

Closings.layout = {
    breadcrumbs: [
        {
            title: '月次締め',
            href: closingsIndex(),
        },
    ],
};
