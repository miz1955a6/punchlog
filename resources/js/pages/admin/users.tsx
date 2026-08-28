import { Head, router, usePage } from '@inertiajs/react';
import { KeyRound, Pencil, Plus, UserMinus, UserPlus } from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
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
import {
    deactivate as usersDeactivate,
    index as usersIndex,
    reactivate as usersReactivate,
    resetPassword as usersResetPassword,
    store as usersStore,
    update as usersUpdate,
} from '@/routes/admin/users';

type Role = 'employee' | 'manager' | 'admin';

type Blockers = {
    pendingCorrections: number;
    incompleteSessions: number;
    subordinates: number;
};

type UserRow = {
    id: number;
    name: string;
    email: string;
    role: Role;
    managerId: number | null;
    managerName: string | null;
    active: boolean;
    blockers: Blockers | null;
};

type IssuedCredential = {
    name: string;
    email: string;
    password: string;
};

export type UsersProps = {
    users: UserRow[];
    managerCandidates: { id: number; name: string }[];
    issuedCredential: IssuedCredential | null;
};

const roleLabels: Record<Role, string> = {
    employee: '一般社員',
    manager: '上長',
    admin: '管理者',
};

const NO_MANAGER = 'none';

type FormState = {
    name: string;
    email: string;
    role: Role;
    managerId: string;
};

const emptyForm: FormState = {
    name: '',
    email: '',
    role: 'employee',
    managerId: NO_MANAGER,
};

export default function Users({
    users,
    managerCandidates,
    issuedCredential,
}: UsersProps) {
    const { errors } = usePage().props;
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<UserRow | null>(null);
    const [deactivating, setDeactivating] = useState<UserRow | null>(null);
    const [resetting, setResetting] = useState<UserRow | null>(null);
    const [form, setForm] = useState<FormState>(emptyForm);
    const [formError, setFormError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);

    const patch = (changes: Partial<FormState>) =>
        setForm((prev) => ({ ...prev, ...changes }));

    const showError = (received: Record<string, string>) =>
        setFormError(
            received.user ??
                Object.values(received)[0] ??
                '保存できませんでした。',
        );

    const closeDialogs = () => {
        setCreating(false);
        setEditing(null);
        setDeactivating(null);
        setResetting(null);
        setFormError(null);
    };

    const payload = () => ({
        name: form.name,
        email: form.email,
        role: form.role,
        manager_id:
            form.managerId === NO_MANAGER ? null : Number(form.managerId),
    });

    const submit = () => {
        setProcessing(true);
        setFormError(null);

        const options = {
            preserveScroll: true,
            onSuccess: () => closeDialogs(),
            onError: showError,
            onFinish: () => setProcessing(false),
        };

        if (editing) {
            router.patch(
                usersUpdate({ user: editing.id }).url,
                payload(),
                options,
            );

            return;
        }

        router.post(usersStore().url, payload(), options);
    };

    const act = (url: string) => {
        setProcessing(true);
        setFormError(null);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onSuccess: () => closeDialogs(),
                onError: showError,
                onFinish: () => setProcessing(false),
            },
        );
    };

    const startCreating = () => {
        setForm(emptyForm);
        setFormError(null);
        setCreating(true);
    };

    const startEditing = (user: UserRow) => {
        setForm({
            name: user.name,
            email: user.email,
            role: user.role,
            managerId:
                user.managerId === null ? NO_MANAGER : String(user.managerId),
        });
        setFormError(null);
        setEditing(user);
    };

    /**
     * 上長の選択肢。無効化された上長が設定されたままだと候補に現れず、
     * トリガーが空欄になる (「なし」に見えるのに保存すると元の値が残る)。
     * 現在の上長は候補外でも必ず出す。
     */
    const managerOptions = () => {
        const options = managerCandidates.filter(
            (candidate) => candidate.id !== editing?.id,
        );

        if (
            editing?.managerId != null &&
            !options.some((option) => option.id === editing.managerId)
        ) {
            return [
                {
                    id: editing.managerId,
                    name: `${editing.managerName ?? '不明'}(無効)`,
                },
                ...options,
            ];
        }

        return options;
    };

    /**
     * 権限の強い順に並べる。無効化されたユーザーはまとめて末尾に置き、
     * 現役の名簿を読むときの視界から外す。
     */
    const groups = () => {
        const active = users.filter((user) => user.active);
        const byRole = (role: Role) =>
            active.filter((user) => user.role === role);

        return [
            { title: '管理者', members: byRole('admin'), muted: false },
            { title: '上長', members: byRole('manager'), muted: false },
            { title: '一般社員', members: byRole('employee'), muted: false },
            {
                title: '無効',
                members: users.filter((user) => !user.active),
                muted: true,
            },
        ].filter((group) => group.members.length > 0);
    };

    const blockerNotes = (blockers: Blockers | null) =>
        blockers === null
            ? []
            : [
                  blockers.pendingCorrections > 0 &&
                      `承認待ちの修正申請が ${blockers.pendingCorrections} 件あります`,
                  blockers.incompleteSessions > 0 &&
                      `退勤打刻のない勤務が ${blockers.incompleteSessions} 件あります`,
                  blockers.subordinates > 0 &&
                      `部下が ${blockers.subordinates} 人います。上長の付け替えが必要です`,
              ].filter((note): note is string => typeof note === 'string');

    return (
        <>
            <Head title="ユーザー管理" />
            <div className="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-4 p-4">
                <div className="flex items-center justify-between">
                    <h1 className="text-xl font-semibold">ユーザー管理</h1>
                    <Button onClick={startCreating}>
                        <Plus className="size-4" /> 社員を登録
                    </Button>
                </div>

                {issuedCredential && (
                    <Alert>
                        <AlertDescription className="flex flex-col gap-1">
                            <span className="font-medium">
                                {issuedCredential.name}{' '}
                                の初期パスワードを発行しました
                            </span>
                            <span className="font-mono text-sm">
                                {issuedCredential.email} /{' '}
                                {issuedCredential.password}
                            </span>
                            <span className="text-xs text-muted-foreground">
                                この画面を離れると再表示できません。本人に伝え、初回ログイン後に変更してもらってください。
                            </span>
                        </AlertDescription>
                    </Alert>
                )}

                {errors.user &&
                    !creating &&
                    !editing &&
                    !deactivating &&
                    !resetting && (
                        <Alert variant="destructive">
                            <AlertDescription>{errors.user}</AlertDescription>
                        </Alert>
                    )}

                {groups().map((group) => (
                    <section key={group.title} className="flex flex-col gap-2">
                        <div className="flex items-baseline gap-2">
                            <h2
                                className={`text-base font-semibold ${group.muted ? 'text-muted-foreground' : ''}`}
                            >
                                {group.title}
                            </h2>
                            <span className="text-xs text-muted-foreground">
                                {group.members.length}名
                            </span>
                        </div>
                        <Card
                            className={group.muted ? 'bg-muted/40' : undefined}
                        >
                            <CardContent className="p-0">
                                <ul className="divide-y">
                                    {group.members.map((user) => (
                                        <li
                                            key={user.id}
                                            className="flex flex-wrap items-center justify-between gap-2 px-4 py-3"
                                        >
                                            <span className="flex flex-col gap-1">
                                                <span className="flex items-center gap-2">
                                                    <span className="font-medium">
                                                        {user.name}
                                                    </span>
                                                    {group.muted && (
                                                        <span className="text-xs text-muted-foreground">
                                                            {
                                                                roleLabels[
                                                                    user.role
                                                                ]
                                                            }
                                                        </span>
                                                    )}
                                                    {user.managerName && (
                                                        <span className="text-xs text-muted-foreground">
                                                            上長:{' '}
                                                            {user.managerName}
                                                        </span>
                                                    )}
                                                </span>
                                                <span className="text-sm text-muted-foreground">
                                                    {user.email}
                                                </span>
                                            </span>
                                            <span className="flex items-center gap-1">
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label="編集"
                                                    onClick={() =>
                                                        startEditing(user)
                                                    }
                                                >
                                                    <Pencil className="size-4" />
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label="パスワードを再発行"
                                                    onClick={() =>
                                                        setResetting(user)
                                                    }
                                                >
                                                    <KeyRound className="size-4" />
                                                </Button>
                                                {user.active ? (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label="無効化"
                                                        onClick={() =>
                                                            setDeactivating(
                                                                user,
                                                            )
                                                        }
                                                    >
                                                        <UserMinus className="size-4" />
                                                    </Button>
                                                ) : (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label="再有効化"
                                                        disabled={processing}
                                                        onClick={() =>
                                                            act(
                                                                usersReactivate(
                                                                    {
                                                                        user: user.id,
                                                                    },
                                                                ).url,
                                                            )
                                                        }
                                                    >
                                                        <UserPlus className="size-4" />
                                                    </Button>
                                                )}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </CardContent>
                        </Card>
                    </section>
                ))}
            </div>

            <Dialog
                open={creating || editing !== null}
                onOpenChange={(open) => !open && closeDialogs()}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {editing ? '社員情報を編集' : '社員を登録'}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="flex flex-col gap-3">
                        {formError && (
                            <Alert variant="destructive">
                                <AlertDescription>{formError}</AlertDescription>
                            </Alert>
                        )}
                        <div className="flex flex-col gap-2">
                            <Label htmlFor="user-name">氏名</Label>
                            <Input
                                id="user-name"
                                value={form.name}
                                onChange={(event) =>
                                    patch({ name: event.target.value })
                                }
                            />
                        </div>
                        <div className="flex flex-col gap-2">
                            <Label htmlFor="user-email">メールアドレス</Label>
                            <Input
                                id="user-email"
                                type="email"
                                value={form.email}
                                onChange={(event) =>
                                    patch({ email: event.target.value })
                                }
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="flex flex-col gap-2">
                                <Label>ロール</Label>
                                <Select
                                    value={form.role}
                                    onValueChange={(value) =>
                                        patch({ role: value as Role })
                                    }
                                >
                                    <SelectTrigger aria-label="ロール">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {(
                                            Object.keys(roleLabels) as Role[]
                                        ).map((role) => (
                                            <SelectItem key={role} value={role}>
                                                {roleLabels[role]}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="flex flex-col gap-2">
                                <Label>上長</Label>
                                <Select
                                    value={form.managerId}
                                    onValueChange={(value) =>
                                        patch({ managerId: value })
                                    }
                                >
                                    <SelectTrigger aria-label="上長">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={NO_MANAGER}>
                                            なし
                                        </SelectItem>
                                        {managerOptions().map((candidate) => (
                                            <SelectItem
                                                key={candidate.id}
                                                value={String(candidate.id)}
                                            >
                                                {candidate.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                        {!editing && (
                            <p className="text-xs text-muted-foreground">
                                初期パスワードは登録時に自動生成し、1度だけ表示します。
                            </p>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant="secondary" onClick={closeDialogs}>
                            キャンセル
                        </Button>
                        <Button
                            disabled={
                                processing ||
                                form.name.trim() === '' ||
                                form.email.trim() === ''
                            }
                            onClick={submit}
                        >
                            {editing ? '保存する' : '登録する'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={resetting !== null}
                onOpenChange={(open) => !open && closeDialogs()}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {resetting?.name} のパスワードを再発行しますか?
                        </DialogTitle>
                    </DialogHeader>
                    <div className="flex flex-col gap-3">
                        {formError && (
                            <Alert variant="destructive">
                                <AlertDescription>{formError}</AlertDescription>
                            </Alert>
                        )}
                        <p className="text-sm text-muted-foreground">
                            現在のパスワードは使えなくなり、ログイン中のセッションとパスキーも失効します。新しいパスワードは1度だけ表示するので、本人に伝えてください。
                        </p>
                    </div>
                    <DialogFooter>
                        <Button variant="secondary" onClick={closeDialogs}>
                            キャンセル
                        </Button>
                        <Button
                            disabled={processing}
                            onClick={() =>
                                resetting &&
                                act(
                                    usersResetPassword({ user: resetting.id })
                                        .url,
                                )
                            }
                        >
                            再発行する
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deactivating !== null}
                onOpenChange={(open) => !open && closeDialogs()}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {deactivating?.name} を無効化しますか?
                        </DialogTitle>
                    </DialogHeader>
                    <div className="flex flex-col gap-3">
                        {formError && (
                            <Alert variant="destructive">
                                <AlertDescription>{formError}</AlertDescription>
                            </Alert>
                        )}
                        <p className="text-sm text-muted-foreground">
                            ログイン・打刻ができなくなり、セッションとパスキーは即時失効します。勤怠データは保存義務があるため残ります。
                        </p>
                        {blockerNotes(deactivating?.blockers ?? null).length >
                            0 && (
                            <Alert variant="destructive">
                                <AlertDescription>
                                    <span className="mb-1 block font-medium">
                                        解消しておくことを推奨します
                                    </span>
                                    <ul className="list-inside list-disc">
                                        {blockerNotes(
                                            deactivating?.blockers ?? null,
                                        ).map((note) => (
                                            <li key={note}>{note}</li>
                                        ))}
                                    </ul>
                                </AlertDescription>
                            </Alert>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant="secondary" onClick={closeDialogs}>
                            キャンセル
                        </Button>
                        <Button
                            variant="destructive"
                            disabled={processing}
                            onClick={() =>
                                deactivating &&
                                act(
                                    usersDeactivate({ user: deactivating.id })
                                        .url,
                                )
                            }
                        >
                            無効化する
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

Users.layout = {
    breadcrumbs: [
        {
            title: 'ユーザー管理',
            href: usersIndex(),
        },
    ],
};
