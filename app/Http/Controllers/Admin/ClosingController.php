<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\InvalidClosing;
use App\Http\Controllers\Controller;
use App\Models\Closing;
use App\Models\User;
use App\Services\AttendanceCalculator;
use App\Services\ClosingService;
use App\Support\YearMonth;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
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
            $service->close($user, $this->requireMonth($request));
        } catch (InvalidClosing $exception) {
            return back()->withErrors(['closing' => __("closing.{$exception->reason}")]);
        }

        return back();
    }

    public function reopen(Request $request, ClosingService $service): RedirectResponse
    {
        $user = $this->adminUser($request);

        try {
            $service->reopen($user, $this->requireMonth($request));
        } catch (InvalidClosing $exception) {
            return back()->withErrors(['closing' => __("closing.{$exception->reason}")]);
        }

        return back();
    }

    /**
     * 給与ソフト連携用の月次集計CSV (F-07)。UTF-8 BOM 付き。
     * 時間外・深夜は丸め適用後の給与用値 (ADR-0008)。
     */
    public function csv(Request $request, AttendanceCalculator $calculator, ClosingService $service): HttpResponse
    {
        $admin = $this->adminUser($request);
        // 個人データの持ち出しと締め操作は黙ったフォールバックをしない (レビュー指摘)
        $month = $this->requireMonth($request);

        $rows = [[
            '社員ID', '氏名', 'メールアドレス', '年月', '実労働(分)', '法定内(分)',
            '時間外60h以内(分)', '時間外60h超(分)', '深夜(分)', '未完了日数',
        ]];

        // 無効化ユーザーも対象に残す (ADR-0009: 保存義務・勤務月の給与支払)
        $users = User::query()->select(['id', 'name', 'email'])->orderBy('id')->get();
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
                fn (string $value) => $this->csvCell($value),
                $row,
            )),
            $rows,
        ))."\r\n";

        $service->auditCsvExport($admin, $month, count($rows) - 1);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"kintai_{$month}.csv\"",
        ]);
    }

    /**
     * CSV セルのエスケープ。引用符の二重化に加え、= + - @ 等で始まる値には
     * アポストロフィを前置して数式として評価されないようにする
     * (CSV インジェクション対策。氏名はユーザーが自由に設定できるため)。
     */
    private function csvCell(string $value): string
    {
        if (preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            $value = "'".$value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }

    private function adminUser(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        abort_unless($user->isAdmin(), 403);

        return $user;
    }

    /**
     * 表示用: 不正値は現在月にフォールバックする。
     */
    private function monthParam(Request $request): string
    {
        $month = $request->query('month') ?? $request->input('month');

        return YearMonth::isValid($month) ? $month : YearMonth::current();
    }

    /**
     * 書き込み・エクスポート用: 不正値は 422 で拒否する(意図しない月を
     * 締める/持ち出す事故を防ぐ)。
     */
    private function requireMonth(Request $request): string
    {
        $validated = $request->validate([
            'month' => ['required', 'string', 'regex:'.YearMonth::PATTERN],
        ]);

        return $validated['month'];
    }
}
