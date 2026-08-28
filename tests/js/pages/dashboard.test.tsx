import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import Dashboard from '@/pages/dashboard';
import { store as punchStore } from '@/routes/punch';
import { router } from '../support/inertia';

/**
 * 打刻画面は勤務状態で操作を出し分ける。ここを間違えると休憩中に退勤できたり
 * 退勤後にもう一度出勤できたりするが、サーバの Pest は props までしか見ない。
 */
const props = {
    workDate: '2026-08-29',
    punches: [],
    staleSessionDate: null,
    defaultLocation: 'office' as const,
};

const buttonNames = () =>
    screen.queryAllByRole('button').map((button) => button.textContent?.trim());

describe('打刻画面の状態ごとの操作', () => {
    it('未出勤では出勤だけを出す', () => {
        render(<Dashboard {...props} state="not_started" />);

        expect(screen.getByRole('button', { name: '出勤' })).toBeEnabled();
        expect(buttonNames()).not.toContain('退勤');
        expect(buttonNames()).not.toContain('休憩開始');
    });

    it('勤務中は休憩開始と退勤を出す', () => {
        render(<Dashboard {...props} state="working" />);

        expect(screen.getByRole('button', { name: '休憩開始' })).toBeEnabled();
        expect(screen.getByRole('button', { name: '退勤' })).toBeEnabled();
        expect(buttonNames()).not.toContain('出勤');
    });

    it('休憩中は休憩終了だけを出す (退勤は休憩を閉じてから)', () => {
        render(<Dashboard {...props} state="on_break" />);

        expect(screen.getByRole('button', { name: '休憩終了' })).toBeEnabled();
        expect(buttonNames()).not.toContain('退勤');
        expect(buttonNames()).not.toContain('休憩開始');
    });

    it('退勤済みでは打刻ボタンを出さず、修正申請へ誘導する', () => {
        render(<Dashboard {...props} state="finished" />);

        expect(buttonNames()).not.toContain('出勤');
        expect(
            screen.getByText(/打刻の変更は修正申請から行えます/),
        ).toBeInTheDocument();
    });

    it('退勤は確認をはさむ (押しただけでは打刻しない)', async () => {
        render(<Dashboard {...props} state="working" />);

        await userEvent.click(screen.getByRole('button', { name: '退勤' }));

        expect(router.post).not.toHaveBeenCalled();
        expect(screen.getByRole('dialog')).toBeInTheDocument();
    });

    it('休憩開始はそのまま打刻する', async () => {
        render(<Dashboard {...props} state="working" />);

        await userEvent.click(screen.getByRole('button', { name: '休憩開始' }));

        expect(router.post).toHaveBeenCalledWith(
            punchStore().url,
            { type: 'break_start' },
            expect.anything(),
        );
    });

    it('前日の未退勤が残っていると当日の出勤の前に警告を出す', () => {
        render(
            <Dashboard
                {...props}
                state="not_started"
                staleSessionDate="2026-08-28"
            />,
        );

        expect(
            screen.getByText(/8\/28\(金\) の勤務が退勤打刻のないまま/),
        ).toBeInTheDocument();
    });
});
