import { describe, expect, it } from 'vitest';
import { formatMd, minutesToHmm, monthTitle } from '@/lib/attendance';

/**
 * 表示フォーマットは design-guidelines.md の取り決め。サーバ側の Pest は
 * props の数値までしか見ないため、H:mm や M/D(曜) が崩れても気づけない。
 */
describe('minutesToHmm', () => {
    it('分を H:mm にする (小数時間表記は使わない)', () => {
        expect(minutesToHmm(65)).toBe('1:05');
    });

    it('0 分でも 0:00 と桁を揃える', () => {
        expect(minutesToHmm(0)).toBe('0:00');
    });

    it('10 時間を超えても時間側を切らない', () => {
        expect(minutesToHmm(605)).toBe('10:05');
    });

    it('負の分は符号を先頭にまとめる', () => {
        // 今のサーバは負の分を返さないが、差分表示を足したときに
        // -2:-30 のような表記が出ないようにしておく
        expect(minutesToHmm(-90)).toBe('-1:30');
    });
});

describe('formatMd', () => {
    it('日付を M/D(曜) にする', () => {
        expect(formatMd('2026-08-06')).toBe('8/6(木)');
    });

    it('月日のゼロ埋めは落とす', () => {
        expect(formatMd('2026-09-01')).toBe('9/1(火)');
    });
});

describe('monthTitle', () => {
    it('月を YYYY年M月 にする', () => {
        expect(monthTitle('2026-08')).toBe('2026年8月');
    });
});
