export type WorkSessionState =
    'not_started' | 'working' | 'on_break' | 'finished';

export type PunchType = 'clock_in' | 'clock_out' | 'break_start' | 'break_end';

export type WorkLocation = 'office' | 'client' | 'remote';

export type PunchRow = {
    type: PunchType;
    time: string;
    workLocation: WorkLocation;
};

export type AttendanceDay = {
    date: string;
    weekday: number;
    workLocation: WorkLocation;
    clockIn: string | null;
    clockOut: string | null;
    breakMinutes: number;
    actualMinutes: number;
    overtimeMinutes: number;
    nightMinutes: number;
    incomplete: boolean;
};

export type AttendanceTotals = {
    actualMinutes: number;
    statutoryMinutes: number;
    overtimeMinutes: number;
    overtimeOverSixtyMinutes: number;
    nightMinutes: number;
    incompleteCount: number;
};

export const stateLabels: Record<WorkSessionState, string> = {
    not_started: '未出勤',
    working: '勤務中',
    on_break: '休憩中',
    finished: '退勤済み',
};

export const punchTypeLabels: Record<PunchType, string> = {
    clock_in: '出勤',
    clock_out: '退勤',
    break_start: '休憩開始',
    break_end: '休憩終了',
};

export const workLocationLabels: Record<WorkLocation, string> = {
    office: '社内',
    client: '客先',
    remote: '在宅',
};

export const weekdayLabels = ['日', '月', '火', '水', '木', '金', '土'];

/** 分を H:mm 表記にする (design-guidelines.md)。小数時間表記は使わない */
export function minutesToHmm(minutes: number): string {
    // 符号は先頭にまとめる (絶対値で割らないと -1:-30 のような表記になる)
    const sign = minutes < 0 ? '-' : '';
    const absolute = Math.abs(minutes);
    const hours = Math.floor(absolute / 60);
    const rest = String(absolute % 60).padStart(2, '0');

    return `${sign}${hours}:${rest}`;
}

/** 日付を M/D(曜) 表記にする (design-guidelines.md) */
export function formatMd(date: string): string {
    const [, m, d] = date.split('-');
    const weekday = weekdayLabels[new Date(`${date}T00:00:00`).getDay()];

    return `${Number(m)}/${Number(d)}(${weekday})`;
}

export type CorrectionStatus = 'pending' | 'approved' | 'rejected';

export type CorrectionPunchItem = {
    type: PunchType;
    punched_at: string;
    work_location: WorkLocation;
};

export const correctionStatusLabels: Record<CorrectionStatus, string> = {
    pending: '承認待ち',
    approved: '承認済み',
    rejected: '差戻し',
};

export const correctionStatusStyles: Record<CorrectionStatus, string> = {
    pending: 'bg-amber-500/15 text-amber-800 dark:text-amber-400',
    approved: 'bg-green-500/15 text-green-800 dark:text-green-400',
    rejected: 'bg-red-500/15 text-red-800 dark:text-red-400',
};

/** 月を YYYY年M月 表記にする */
export function monthTitle(month: string): string {
    const [year, m] = month.split('-');

    return `${year}年${Number(m)}月`;
}
