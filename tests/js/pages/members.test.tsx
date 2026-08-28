import { render, screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import Members from '@/pages/members/index';

const member = {
    id: 1,
    name: '田中 大輔',
    role: 'employee' as const,
    managerName: '鈴木 美咲',
    active: true,
    self: false,
    actualMinutes: 9510,
    overtimeMinutes: 390,
    incompleteCount: 0,
};

const rowOf = (name: string) =>
    screen.getByRole('link', { name: new RegExp(name) });

describe('メンバー一覧', () => {
    it('実労働と時間外を H:mm で並べる', () => {
        render(<Members month="2026-08" members={[member]} />);

        const row = rowOf('田中 大輔');

        expect(within(row).getByText('158:30')).toBeInTheDocument();
        expect(within(row).getByText('6:30')).toBeInTheDocument();
    });

    it('自分の行と無効化された社員が見分けられる', () => {
        render(
            <Members
                month="2026-08"
                members={[
                    { ...member, self: true },
                    { ...member, id: 2, name: '退職者', active: false },
                ]}
            />,
        );

        expect(
            within(rowOf('田中 大輔')).getByText('自分'),
        ).toBeInTheDocument();
        expect(within(rowOf('退職者')).getByText('無効')).toBeInTheDocument();
    });

    it('未確定の日数は件数つきで出す (当日の勤務中も含むため警告色にはしない)', () => {
        render(
            <Members
                month="2026-08"
                members={[{ ...member, incompleteCount: 2 }]}
            />,
        );

        expect(screen.getByText(/未確定\s*2\s*日/)).toBeInTheDocument();
    });

    it('行から対象社員の月次勤怠へ辿れる', () => {
        render(<Members month="2026-07" members={[member]} />);

        expect(rowOf('田中 大輔')).toHaveAttribute(
            'href',
            expect.stringContaining('month=2026-07'),
        );
    });
});
