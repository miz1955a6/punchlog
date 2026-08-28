import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import Alerts from '@/pages/alerts/index';

/**
 * アラートは「給与計算までに潰す要対応」と「傾向を見る監視」を分ける画面。
 * 区分と強調の付け方そのものが仕様なので、ここで固定する (PR #45 のレビューで、
 * 締めを止めない打刻漏れに「締めができません」と書いていた誤りが見つかった)。
 */
const empty = {
    missing: [],
    incomplete: [],
    overtime: [],
    settlement: [],
    calendarError: null,
};

const cardOf = (title: string) =>
    screen.getByText(title).closest('[data-slot="card"]');

describe('アラート画面', () => {
    it('件数が 0 のときは空だと言い切る', () => {
        render(<Alerts {...empty} />);

        expect(
            screen.getByText('未退勤の勤務はありません'),
        ).toBeInTheDocument();
        expect(screen.getByText('打刻漏れはありません')).toBeInTheDocument();
    });

    it('要対応の説明は月次締めを止めるものだけに限定する', () => {
        render(<Alerts {...empty} />);

        // ClosingService::close() が見るのは承認待ちの修正申請と未完了勤務だけ。
        // 打刻漏れは締めを止めないので「解消しないと締められない」とは書けない
        expect(
            screen.getByText(/未退勤は月次締めも止めます/),
        ).toBeInTheDocument();
    });

    it('左罫は締めを止める未退勤にだけ引く', () => {
        render(
            <Alerts
                {...empty}
                incomplete={[
                    { userId: 1, userName: '中村 涼', workDate: '2026-08-27' },
                ]}
                missing={[
                    { userId: 2, userName: '渡辺 結衣', dates: ['2026-08-06'] },
                ]}
            />,
        );

        expect(cardOf('未退勤の勤務')).toHaveClass('border-l-red-500/70');
        expect(cardOf('打刻漏れ')).not.toHaveClass('border-l-red-500/70');
    });

    it('解消済みの区分は左罫を外す', () => {
        render(<Alerts {...empty} />);

        expect(cardOf('未退勤の勤務')).not.toHaveClass('border-l-red-500/70');
    });

    it('対象の社員から勤怠へ辿れる (アラートが指している月を保つ)', () => {
        render(
            <Alerts
                {...empty}
                incomplete={[
                    { userId: 7, userName: '中村 涼', workDate: '2026-07-27' },
                ]}
            />,
        );

        const link = screen.getByRole('link', { name: '中村 涼' });

        expect(link).toHaveAttribute(
            'href',
            expect.stringContaining('month=2026-07'),
        );
    });

    it('営業日が確定できないときは集計を止めた理由を出す', () => {
        render(<Alerts {...empty} calendarError="祝日データを読めません" />);

        expect(screen.getByText('祝日データを読めません')).toBeInTheDocument();
    });
});
