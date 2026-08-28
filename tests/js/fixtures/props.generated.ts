/* eslint-disable */
// 自動生成 — 手で編集しない。
// 更新: UPDATE_PROPS=1 php artisan test --filter=props
//
// 実レスポンスの props に型注釈を付けたもの。tsc がこの代入を検査するので、
// サーバの props とページの Props 型がずれると型検査で落ちる。

import type { AlertsProps } from '@/pages/alerts/index';
import type { ApprovalsProps } from '@/pages/approvals/index';
import type { AssignmentsProps } from '@/pages/admin/assignments';
import type { AttendanceProps } from '@/pages/attendance';
import type { ClosingsProps } from '@/pages/admin/closings';
import type { CorrectionsProps } from '@/pages/corrections/index';
import type { CreateProps } from '@/pages/corrections/create';
import type { DashboardProps } from '@/pages/dashboard';
import type { MembersProps } from '@/pages/members/index';
import type { UsersProps } from '@/pages/admin/users';

export const dashboard: DashboardProps = {
    defaultLocation: 'office',
    punches: [
        {
            type: 'clock_in',
            time: '09:00',
            workLocation: 'office',
        },
    ],
    staleSessionDate: null,
    state: 'working',
    workDate: '2026-08-26',
};

export const dashboardStale: DashboardProps = {
    defaultLocation: 'office',
    punches: [],
    staleSessionDate: '2026-08-24',
    state: 'not_started',
    workDate: '2026-08-26',
};

export const attendance: AttendanceProps = {
    days: [
        {
            date: '2026-08-03',
            weekday: 1,
            workLocation: 'client',
            clockIn: '09:00',
            clockOut: '19:00',
            breakMinutes: 60,
            actualMinutes: 540,
            overtimeMinutes: 60,
            nightMinutes: 0,
            incomplete: false,
        },
        {
            date: '2026-08-04',
            weekday: 2,
            workLocation: 'client',
            clockIn: '09:00',
            clockOut: '19:00',
            breakMinutes: 60,
            actualMinutes: 540,
            overtimeMinutes: 60,
            nightMinutes: 0,
            incomplete: false,
        },
        {
            date: '2026-08-05',
            weekday: 3,
            workLocation: 'client',
            clockIn: '09:00',
            clockOut: '19:00',
            breakMinutes: 60,
            actualMinutes: 540,
            overtimeMinutes: 60,
            nightMinutes: 0,
            incomplete: false,
        },
        {
            date: '2026-08-25',
            weekday: 2,
            workLocation: 'client',
            clockIn: '09:00',
            clockOut: '19:00',
            breakMinutes: 60,
            actualMinutes: 540,
            overtimeMinutes: 60,
            nightMinutes: 0,
            incomplete: false,
        },
        {
            date: '2026-08-26',
            weekday: 3,
            workLocation: 'office',
            clockIn: '09:00',
            clockOut: null,
            breakMinutes: 0,
            actualMinutes: 0,
            overtimeMinutes: 0,
            nightMinutes: 0,
            incomplete: true,
        },
    ],
    member: null,
    month: '2026-08',
    nextMonth: '2026-09',
    prevMonth: '2026-07',
    totals: {
        actualMinutes: 2160,
        statutoryMinutes: 1920,
        overtimeMinutes: 240,
        overtimeOverSixtyMinutes: 0,
        nightMinutes: 0,
        incompleteCount: 1,
    },
};

export const memberAttendance: AttendanceProps = {
    days: [
        {
            date: '2026-08-03',
            weekday: 1,
            workLocation: 'client',
            clockIn: '09:00',
            clockOut: '19:00',
            breakMinutes: 60,
            actualMinutes: 540,
            overtimeMinutes: 60,
            nightMinutes: 0,
            incomplete: false,
        },
        {
            date: '2026-08-04',
            weekday: 2,
            workLocation: 'client',
            clockIn: '09:00',
            clockOut: '19:00',
            breakMinutes: 60,
            actualMinutes: 540,
            overtimeMinutes: 60,
            nightMinutes: 0,
            incomplete: false,
        },
        {
            date: '2026-08-05',
            weekday: 3,
            workLocation: 'client',
            clockIn: '09:00',
            clockOut: '19:00',
            breakMinutes: 60,
            actualMinutes: 540,
            overtimeMinutes: 60,
            nightMinutes: 0,
            incomplete: false,
        },
        {
            date: '2026-08-25',
            weekday: 2,
            workLocation: 'client',
            clockIn: '09:00',
            clockOut: '19:00',
            breakMinutes: 60,
            actualMinutes: 540,
            overtimeMinutes: 60,
            nightMinutes: 0,
            incomplete: false,
        },
        {
            date: '2026-08-26',
            weekday: 3,
            workLocation: 'office',
            clockIn: '09:00',
            clockOut: null,
            breakMinutes: 0,
            actualMinutes: 0,
            overtimeMinutes: 0,
            nightMinutes: 0,
            incomplete: true,
        },
    ],
    member: {
        id: 103,
        name: '田中 大輔',
        active: true,
    },
    month: '2026-08',
    nextMonth: '2026-09',
    prevMonth: '2026-07',
    totals: {
        actualMinutes: 2160,
        statutoryMinutes: 1920,
        overtimeMinutes: 240,
        overtimeOverSixtyMinutes: 0,
        nightMinutes: 0,
        incompleteCount: 1,
    },
};

export const corrections: CorrectionsProps = {
    requests: [
        {
            id: 302,
            workDate: '2026-08-06',
            status: 'pending',
            reason: '客先で打刻を忘れました。入退館記録では 9:00 入館・18:00 退館です。',
            reviewComment: null,
        },
        {
            id: 301,
            workDate: '2026-08-05',
            status: 'approved',
            reason: '障害対応で 20:00 まで作業しましたが、退勤打刻が定時のままでした。',
            reviewComment: '作業ログと一致することを確認しました。',
        },
    ],
};

export const correctionsCreate: CreateProps = {
    current: [
        {
            type: 'clock_in',
            punched_at: '2026-08-25 09:00',
            work_location: 'client',
        },
        {
            type: 'break_start',
            punched_at: '2026-08-25 12:00',
            work_location: 'client',
        },
        {
            type: 'break_end',
            punched_at: '2026-08-25 13:00',
            work_location: 'client',
        },
        {
            type: 'clock_out',
            punched_at: '2026-08-25 19:00',
            work_location: 'client',
        },
    ],
    workDate: '2026-08-25',
};

export const approvals: ApprovalsProps = {
    requests: [
        {
            id: 302,
            userName: '田中 大輔',
            workDate: '2026-08-06',
            reason: '客先で打刻を忘れました。入退館記録では 9:00 入館・18:00 退館です。',
            before: [],
            after: [
                {
                    type: 'clock_in',
                    punched_at: '09:00',
                    work_location: 'client',
                },
                {
                    type: 'clock_out',
                    punched_at: '18:00',
                    work_location: 'client',
                },
            ],
            createdAt: '2026-08-26',
        },
    ],
};

export const members: MembersProps = {
    members: [
        {
            id: 104,
            name: '伊藤 翔',
            role: 'employee',
            managerName: '鈴木 美咲',
            active: true,
            self: false,
            actualMinutes: 10800,
            overtimeMinutes: 3600,
            incompleteCount: 0,
        },
        {
            id: 105,
            name: '渡辺 結衣',
            role: 'employee',
            managerName: '鈴木 美咲',
            active: true,
            self: false,
            actualMinutes: 0,
            overtimeMinutes: 0,
            incompleteCount: 1,
        },
        {
            id: 103,
            name: '田中 大輔',
            role: 'employee',
            managerName: '鈴木 美咲',
            active: true,
            self: false,
            actualMinutes: 2160,
            overtimeMinutes: 240,
            incompleteCount: 1,
        },
        {
            id: 102,
            name: '鈴木 美咲',
            role: 'manager',
            managerName: null,
            active: true,
            self: true,
            actualMinutes: 0,
            overtimeMinutes: 0,
            incompleteCount: 0,
        },
    ],
    month: '2026-08',
};

export const alerts: AlertsProps = {
    calendarError: null,
    incomplete: [
        {
            userId: 105,
            userName: '渡辺 結衣',
            workDate: '2026-08-24',
        },
    ],
    missing: [
        {
            userId: 104,
            userName: '伊藤 翔',
            dates: [
                '2026-08-24',
                '2026-08-25',
            ],
        },
        {
            userId: 101,
            userName: '佐藤 健一',
            dates: [
                '2026-08-03',
                '2026-08-04',
                '2026-08-05',
                '2026-08-06',
                '2026-08-07',
                '2026-08-10',
                '2026-08-12',
                '2026-08-13',
                '2026-08-14',
                '2026-08-17',
                '2026-08-18',
                '2026-08-19',
                '2026-08-20',
                '2026-08-21',
                '2026-08-24',
                '2026-08-25',
            ],
        },
        {
            userId: 105,
            userName: '渡辺 結衣',
            dates: [
                '2026-08-03',
                '2026-08-04',
                '2026-08-05',
                '2026-08-06',
                '2026-08-07',
                '2026-08-10',
                '2026-08-12',
                '2026-08-13',
                '2026-08-14',
                '2026-08-17',
                '2026-08-18',
                '2026-08-19',
                '2026-08-20',
                '2026-08-21',
                '2026-08-25',
            ],
        },
        {
            userId: 103,
            userName: '田中 大輔',
            dates: [
                '2026-08-06',
                '2026-08-07',
                '2026-08-10',
                '2026-08-12',
                '2026-08-13',
                '2026-08-14',
                '2026-08-17',
                '2026-08-18',
                '2026-08-19',
                '2026-08-20',
                '2026-08-21',
                '2026-08-24',
            ],
        },
        {
            userId: 102,
            userName: '鈴木 美咲',
            dates: [
                '2026-08-03',
                '2026-08-04',
                '2026-08-05',
                '2026-08-06',
                '2026-08-07',
                '2026-08-10',
                '2026-08-12',
                '2026-08-13',
                '2026-08-14',
                '2026-08-17',
                '2026-08-18',
                '2026-08-19',
                '2026-08-20',
                '2026-08-21',
                '2026-08-24',
                '2026-08-25',
            ],
        },
    ],
    overtime: [
        {
            userId: 104,
            userName: '伊藤 翔',
            overtimeMinutes: 3600,
            limitMinutes: 2700,
            level: 'warning',
        },
    ],
    settlement: [
        {
            userId: 103,
            userName: '田中 大輔',
            clientName: 'テック商事',
            actualMinutes: 2160,
            projectedMinutes: 2700,
            minMinutes: 8400,
            maxMinutes: 10800,
            status: 'below',
        },
    ],
};

export const closings: ClosingsProps = {
    closing: {
        closedAt: '2026-08-01 10:00',
        closedBy: '佐藤 健一',
    },
    incompleteCount: 0,
    isClosed: true,
    month: '2026-07',
    nextMonth: '2026-08',
    pendingCount: 0,
    prevMonth: '2026-06',
};

export const users: UsersProps = {
    issuedCredential: {
        name: '新入 太郎',
        email: 'newcomer@punchlog.test',
        password: 'temporary-password',
    },
    managerCandidates: [
        {
            id: 101,
            name: '佐藤 健一',
        },
        {
            id: 102,
            name: '鈴木 美咲',
        },
    ],
    users: [
        {
            id: 104,
            name: '伊藤 翔',
            email: 'sho@punchlog.test',
            role: 'employee',
            managerId: 102,
            managerName: '鈴木 美咲',
            active: true,
            blockers: {
                pendingCorrections: 0,
                incompleteSessions: 0,
                subordinates: 0,
            },
        },
        {
            id: 101,
            name: '佐藤 健一',
            email: 'admin@punchlog.test',
            role: 'admin',
            managerId: null,
            managerName: null,
            active: true,
            blockers: {
                pendingCorrections: 0,
                incompleteSessions: 0,
                subordinates: 0,
            },
        },
        {
            id: 105,
            name: '渡辺 結衣',
            email: 'yui@punchlog.test',
            role: 'employee',
            managerId: 102,
            managerName: '鈴木 美咲',
            active: true,
            blockers: {
                pendingCorrections: 0,
                incompleteSessions: 1,
                subordinates: 0,
            },
        },
        {
            id: 103,
            name: '田中 大輔',
            email: 'employee@punchlog.test',
            role: 'employee',
            managerId: 102,
            managerName: '鈴木 美咲',
            active: true,
            blockers: {
                pendingCorrections: 1,
                incompleteSessions: 1,
                subordinates: 0,
            },
        },
        {
            id: 102,
            name: '鈴木 美咲',
            email: 'manager@punchlog.test',
            role: 'manager',
            managerId: null,
            managerName: null,
            active: true,
            blockers: {
                pendingCorrections: 0,
                incompleteSessions: 0,
                subordinates: 3,
            },
        },
    ],
};

export const assignments: AssignmentsProps = {
    currentMonth: '2026-08',
    users: [
        {
            id: 104,
            name: '伊藤 翔',
            assignments: [],
        },
        {
            id: 101,
            name: '佐藤 健一',
            assignments: [],
        },
        {
            id: 105,
            name: '渡辺 結衣',
            assignments: [],
        },
        {
            id: 103,
            name: '田中 大輔',
            assignments: [
                {
                    id: 201,
                    clientName: 'テック商事',
                    startsOn: '2026-04-01',
                    endsOn: null,
                    settlementMinHours: 140,
                    settlementMaxHours: 180,
                },
            ],
        },
        {
            id: 102,
            name: '鈴木 美咲',
            assignments: [],
        },
    ],
};
