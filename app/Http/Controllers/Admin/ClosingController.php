<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\InvalidClosing;
use App\Http\Controllers\Controller;
use App\Models\Closing;
use App\Models\User;
use App\Services\AttendanceCalculator;
use App\Services\ClosingService;
use App\Support\Csv;
use App\Support\YearMonth;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class ClosingController extends Controller
{
    /** 給与CSVで一度に集計する人数。メモリと発行クエリ数の折り合い */
    private const CSV_CHUNK = 100;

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

        // 打刻はまとめて取るが、全社員分を同時に載せない。ユーザー行は退職者も
        // 残るため運用年数とともに増え、一括だとメモリが線形に伸びる
        foreach ($users->chunk(self::CSV_CHUNK) as $chunk) {
            $summaries = $calculator->forUsers($chunk, $month);

            foreach ($chunk as $user) {
                $attendance = $summaries[$user->id];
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
        }

        $service->auditCsvExport($admin, $month, count($rows) - 1);

        return response(Csv::build($rows), 200, [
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
