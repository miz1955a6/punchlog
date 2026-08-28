import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    correctionStatusLabels,
    correctionStatusStyles,
    formatMd,
} from '@/lib/attendance';
import type { CorrectionStatus } from '@/lib/attendance';
import {
    create as correctionsCreate,
    index as correctionsIndex,
} from '@/routes/corrections';

type CorrectionRow = {
    id: number;
    workDate: string;
    status: CorrectionStatus;
    reason: string;
    reviewComment: string | null;
};

export type CorrectionsProps = {
    requests: CorrectionRow[];
};

export default function Corrections({ requests }: CorrectionsProps) {
    return (
        <>
            <Head title="修正申請" />
            <div className="flex flex-1 flex-col gap-4 p-4">
                <div className="flex items-center justify-between">
                    <h1 className="text-xl font-semibold">修正申請</h1>
                    <Button asChild>
                        <Link href={correctionsCreate()}>
                            <Plus className="size-4" /> 新規申請
                        </Link>
                    </Button>
                </div>

                <Card>
                    <CardContent className="p-0">
                        {requests.length === 0 ? (
                            <p className="px-4 py-8 text-center text-sm text-muted-foreground">
                                申請はまだありません
                            </p>
                        ) : (
                            <ul className="divide-y">
                                {requests.map((request) => (
                                    <li
                                        key={request.id}
                                        className="flex flex-col gap-1 px-4 py-3"
                                    >
                                        <div className="flex items-center justify-between">
                                            <span className="font-medium">
                                                {formatMd(request.workDate)}
                                            </span>
                                            <Badge
                                                className={
                                                    correctionStatusStyles[
                                                        request.status
                                                    ]
                                                }
                                            >
                                                {
                                                    correctionStatusLabels[
                                                        request.status
                                                    ]
                                                }
                                            </Badge>
                                        </div>
                                        <p className="text-sm text-muted-foreground">
                                            {request.reason}
                                        </p>
                                        {request.reviewComment && (
                                            <p
                                                className={
                                                    request.status ===
                                                    'rejected'
                                                        ? 'text-sm text-red-800 dark:text-red-400'
                                                        : 'text-sm text-muted-foreground'
                                                }
                                            >
                                                {request.status === 'rejected'
                                                    ? '差戻し理由: '
                                                    : '承認コメント: '}
                                                {request.reviewComment}
                                            </p>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

Corrections.layout = {
    breadcrumbs: [
        {
            title: '修正申請',
            href: correctionsIndex(),
        },
    ],
};
