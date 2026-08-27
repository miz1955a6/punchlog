<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Attendance\WorkDate;
use App\Exceptions\InvalidClosing;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Closing;
use App\Models\User;
use App\Services\AttendanceCalculator;
use App\Services\ClosingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class ClosingController extends Controller
{
    public function index(Request $request, ClosingService $service): Response
    {
        $this->adminUser($request);
        $month = $this->monthParam($request);
        $closing = Closing::query()->with('closedBy:id,name')->where('year_month', $month)->first();
        $base = CarbonImmutable::parse("{$month}-01");

        return Inertia::render('admin/closings', [
            'month' => $month,
            'prevMonth' => $base->subMonth()->format('Y-m'),
            'nextMonth' => $base->addMonth()->format('Y-m'),
            'isClosed' => $closing !== null && $closing->isClosed(),
            'closing' => $closing === null ? null : [
                'closedAt' => $closing->closed_at->setTimezone((string) config('attendance.timezone'))->format('Y-m-d H:i'),
                'closedBy' => $closing->closedBy?->name,
            ],
            'pendingCount' => $service->pendingCorrectionCount($month),
            'incompleteCount' => $service->incompleteSessionCount($month),
        ]);
    }

    public function close(Request $request, ClosingService $service): RedirectResponse
    {
        $user = $this->adminUser($request);

        try {
            $service->close($user, $this->monthParam($request));
        } catch (InvalidClosing $exception) {
            return back()->withErrors(['closing' => __("closing.{$exception->reason}")]);
        }

        return back();
    }

    public function reopen(Request $request, ClosingService $service): RedirectResponse
    {
        $user = $this->adminUser($request);

        try {
            $service->reopen($user, $this->monthParam($request));
        } catch (InvalidClosing $exception) {
            return back()->withErrors(['closing' => __("closing.{$exception->reason}")]);
        }

        return back();
    }

    /**
     * 給与ソフト連携用の月次集計CSV (F-07)。UTF-8 BOM 付き。
     * 時間外・深夜は丸め適用後の給与用値 (ADR-0008)。
     */
    public function csv(Request $request, AttendanceCalculator $calculator): HttpResponse
    {
        $admin = $this->adminUser($request);
        $month = $this->monthParam($request);

        $rows = [[
            '社員ID', '氏名', 'メールアドレス', '年月', '実労働(分)', '法定内(分)',
            '時間外60h以内(分)', '時間外60h超(分)', '深夜(分)', '未完了日数',
        ]];

        $users = User::query()->orderBy('id')->get();
        foreach ($users as $user) {
            $attendance = $calculator->forMonth($user, $month);
            $rows[] = [
                (string) $user->id,
                $user->name,
                $user->email,
                $month,
                (string) $attendance->actualMinutes,
                (string) $attendance->statutoryMinutes,
                (string) ($attendance->roundedOvertimeMinutes - $attendance->roundedOvertimeOverSixtyMinutes),
                (string) $attendance->roundedOvertimeOverSixtyMinutes,
                (string) $attendance->roundedNightMinutes,
                (string) $attendance->incompleteCount,
            ];
        }

        $csv = "\u{FEFF}".implode("\r\n", array_map(
            fn (array $row) => implode(',', array_map(
                fn (string $value) => '"'.str_replace('"', '""', $value).'"',
                $row,
            )),
            $rows,
        ))."\r\n";

        // 個人データの持ち出しを追跡する (F-08 / ADR-0009)
        AuditLog::query()->create([
            'actor_id' => $admin->id,
            'action' => 'csv.exported',
            'auditable_type' => 'closing',
            'auditable_id' => 0,
            'after' => ['year_month' => $month, 'rows' => count($rows) - 1],
        ]);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"kintai_{$month}.csv\"",
        ]);
    }

    private function adminUser(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        abort_unless($user->isAdmin(), 403);

        return $user;
    }

    private function monthParam(Request $request): string
    {
        $month = $request->query('month') ?? $request->input('month');

        if (! is_string($month) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            return substr(WorkDate::of(Carbon::now()), 0, 7);
        }

        return $month;
    }
}
