import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    formatMd,
    punchTypeLabels,
    workLocationLabels,
} from '@/lib/attendance';
import type { CorrectionPunchItem } from '@/lib/attendance';
import {
    approve as approvalsApprove,
    index as approvalsIndex,
    reject as approvalsReject,
} from '@/routes/approvals';

type ApprovalRow = {
    id: number;
    userName: string;
    workDate: string;
    reason: string;
    before: CorrectionPunchItem[];
    after: CorrectionPunchItem[];
    createdAt: string | null;
};

export type ApprovalsProps = {
    requests: ApprovalRow[];
};

function PunchList({
    title,
    items,
}: {
    title: string;
    items: CorrectionPunchItem[];
}) {
    return (
        <div className="flex-1">
            <p className="mb-1 text-xs font-medium text-muted-foreground">
                {title}
            </p>
            {items.length === 0 ? (
                <p className="text-sm text-muted-foreground">打刻なし</p>
            ) : (
                <ul className="flex flex-col gap-1 text-sm">
                    {items.map((item, index) => (
                        <li key={index} className="flex justify-between gap-2">
                            <span>
                                {punchTypeLabels[item.type]}
                                {item.type === 'clock_in' && (
                                    <span className="ml-1 text-muted-foreground">
                                        (
                                        {workLocationLabels[item.work_location]}
                                        )
                                    </span>
                                )}
                            </span>
                            <span className="font-mono tabular-nums">
                                {item.punched_at.slice(5)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

export default function Approvals({ requests }: ApprovalsProps) {
    const { errors } = usePage().props;
    const [rejecting, setRejecting] = useState<ApprovalRow | null>(null);
    const [comment, setComment] = useState('');
    const [processing, setProcessing] = useState(false);

    const approve = (request: ApprovalRow) => {
        setProcessing(true);
        router.post(
            approvalsApprove({ correctionRequest: request.id }).url,
            {},
            { preserveScroll: true, onFinish: () => setProcessing(false) },
        );
    };

    const reject = () => {
        if (!rejecting) {
            return;
        }

        setProcessing(true);
        router.post(
            approvalsReject({ correctionRequest: rejecting.id }).url,
            { comment },
            {
                preserveScroll: true,
                // エラー時はダイアログを開いたまま入力を保持する
                onSuccess: () => {
                    setRejecting(null);
                    setComment('');
                },
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <>
            <Head title="承認" />
            <div className="mx-auto flex w-full max-w-2xl flex-1 flex-col gap-4 p-4">
                <h1 className="text-xl font-semibold">承認待ちの修正申請</h1>

                {errors.approval && (
                    <Alert variant="destructive">
                        <AlertDescription>{errors.approval}</AlertDescription>
                    </Alert>
                )}

                {requests.length === 0 && (
                    <Card>
                        <CardContent className="py-8 text-center text-sm text-muted-foreground">
                            承認待ちの申請はありません
                        </CardContent>
                    </Card>
                )}

                {requests.map((request) => (
                    <Card key={request.id}>
                        <CardHeader>
                            <CardTitle className="text-base">
                                {request.userName} —{' '}
                                {formatMd(request.workDate)}
                            </CardTitle>
                            <p className="text-sm text-muted-foreground">
                                理由: {request.reason}
                            </p>
                        </CardHeader>
                        <CardContent className="flex flex-col gap-4">
                            <div className="flex gap-6">
                                <PunchList
                                    title="変更前"
                                    items={request.before}
                                />
                                <PunchList
                                    title="変更後"
                                    items={request.after}
                                />
                            </div>
                            <div className="flex justify-end gap-2">
                                <Button
                                    variant="outline"
                                    disabled={processing}
                                    onClick={() => setRejecting(request)}
                                >
                                    差戻し
                                </Button>
                                <Button
                                    disabled={processing}
                                    onClick={() => approve(request)}
                                >
                                    承認する
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                ))}
            </div>

            <Dialog
                open={rejecting !== null}
                onOpenChange={(open) => !open && setRejecting(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>申請を差戻す</DialogTitle>
                    </DialogHeader>
                    <div className="flex flex-col gap-2">
                        <Label htmlFor="reject-comment">差戻し理由(必須)</Label>
                        {errors.comment && (
                            <p className="text-sm text-red-800 dark:text-red-400">
                                {errors.comment}
                            </p>
                        )}
                        <textarea
                            id="reject-comment"
                            value={comment}
                            onChange={(event) => setComment(event.target.value)}
                            maxLength={1000}
                            rows={3}
                            className="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            placeholder="例: 退勤時刻を確認してください"
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            variant="secondary"
                            onClick={() => setRejecting(null)}
                        >
                            キャンセル
                        </Button>
                        <Button
                            disabled={processing || comment.trim() === ''}
                            onClick={reject}
                        >
                            差戻す
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

Approvals.layout = {
    breadcrumbs: [
        {
            title: '承認',
            href: approvalsIndex(),
        },
    ],
};
