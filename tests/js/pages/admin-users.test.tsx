import { render, screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import Users from '@/pages/admin/users';

/**
 * ユーザー管理は権限の強い順に並べ、無効化された社員を末尾にまとめる。
 * 無効グループだけは役割で分かれないため、行に役割が残っているかを見る
 * (PR #45 のレビューで、まとめた結果 役割が消えていた指摘があった)。
 */
const user = {
    id: 1,
    name: '田中 大輔',
    email: 'employee@punchlog.test',
    role: 'employee' as const,
    managerId: 2,
    managerName: '鈴木 美咲',
    active: true,
    blockers: null,
};

const base = { managerCandidates: [], issuedCredential: null };

const groupOf = (title: string) => {
    const heading = screen.getByRole('heading', { name: title, level: 2 });

    return heading.closest('section') as HTMLElement;
};

describe('ユーザー管理', () => {
    it('権限の強い順に区分を並べ、無効化された社員は末尾にまとめる', () => {
        render(
            <Users
                {...base}
                users={[
                    { ...user, id: 1, name: '一般', role: 'employee' },
                    { ...user, id: 2, name: '管理', role: 'admin' },
                    { ...user, id: 3, name: '上長', role: 'manager' },
                    { ...user, id: 4, name: '退職', active: false },
                ]}
            />,
        );

        expect(
            screen
                .getAllByRole('heading', { level: 2 })
                .map((heading) => heading.textContent),
        ).toEqual(['管理者', '上長', '一般社員', '無効']);
    });

    it('無効グループでも役割が読める (役割で分かれない区分のため)', () => {
        render(
            <Users
                {...base}
                users={[
                    { ...user, name: '退職', role: 'manager', active: false },
                ]}
            />,
        );

        expect(within(groupOf('無効')).getByText('上長')).toBeInTheDocument();
    });

    it('無効グループは面の色と見出しの色で区別する', () => {
        render(<Users {...base} users={[{ ...user, active: false }]} />);

        const heading = screen.getByRole('heading', { name: '無効', level: 2 });
        const card = groupOf('無効').querySelector('[data-slot="card"]');

        // クラスは className の文字列結合で組んでいる。区切りの空白が抜けると
        // font-semiboldtext-muted-foreground となり、どちらも効かなくなる
        expect(heading).toHaveClass('font-semibold', 'text-muted-foreground');
        // opacity で落とすと説明文が 2.71:1 まで下がり、操作も沈む (PR #45)
        expect(card?.className).not.toMatch(/\bopacity-/);
    });

    it('無効グループの操作は再有効化になる', () => {
        render(<Users {...base} users={[{ ...user, active: false }]} />);

        expect(
            screen.getByRole('button', { name: '再有効化' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: '無効化' }),
        ).not.toBeInTheDocument();
    });

    it('該当者のいない区分は出さない', () => {
        render(<Users {...base} users={[user]} />);

        expect(
            screen.queryByRole('heading', { name: '無効', level: 2 }),
        ).not.toBeInTheDocument();
    });

    it('発行した初期パスワードは一度きりだと伝える', () => {
        render(
            <Users
                {...base}
                users={[user]}
                issuedCredential={{
                    name: '田中 大輔',
                    email: 'employee@punchlog.test',
                    password: 'temp-password',
                }}
            />,
        );

        expect(
            screen.getByText(/この画面を離れると再表示できません/),
        ).toBeInTheDocument();
    });
});
