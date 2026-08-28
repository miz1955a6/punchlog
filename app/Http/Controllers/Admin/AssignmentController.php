<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Attendance\DailyAttendance;
use App\Exceptions\InvalidAssignment;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\User;
use App\Services\AssignmentService;
use App\Services\AttendanceCalculator;
use App\Support\Csv;
use App\Support\YearMonth;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class AssignmentController extends Controller
{
    public function index(Request $request): Response
    {
        $this->adminUser($request);

        $users = User::query()
            ->active()
            ->with(['assignments' => fn ($query) => $query->orderByDesc('starts_on')->orderByDesc('id')])
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'assignments' => $user->assignments->map(fn (Assignment $assignment) => [
                    'id' => $assignment->id,
                    'clientName' => $assignment->client_name,
                    'startsOn' => $assignment->starts_on->toDateString(),
                    'endsOn' => $assignment->ends_on?->toDateString(),
                    'settlementMinHours' => $assignment->settlement_min_hours,
                    'settlementMaxHours' => $assignment->settlement_max_hours,
                ])->values(),
            ]);

        return Inertia::render('admin/assignments', [
            'users' => $users,
            'currentMonth' => YearMonth::current(),
        ]);
    }

    public function store(Request $request, AssignmentService $service): RedirectResponse
    {
        $admin = $this->adminUser($request);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'client_name' => ['required', 'string', 'max:255'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'settlement_min_hours' => ['nullable', 'integer', 'min:0', 'max:400'],
            'settlement_max_hours' => ['nullable', 'integer', 'min:0', 'max:400'],
        ]);

        try {
            $service->create($admin, $validated);
        } catch (InvalidAssignment $exception) {
            return back()->withErrors(['assignment' => __("assignment.{$exception->reason}")]);
        }

        return back();
    }

    public function update(Request $request, Assignment $assignment, AssignmentService $service): RedirectResponse
    {
        $admin = $this->adminUser($request);

        $validated = $request->validate([
            'client_name' => ['required', 'string', 'max:255'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'settlement_min_hours' => ['nullable', 'integer', 'min:0', 'max:400'],
            'settlement_max_hours' => ['nullable', 'integer', 'min:0', 'max:400'],
        ]);

        try {
            $service->update($admin, $assignment, $validated);
        } catch (InvalidAssignment $exception) {
            return back()->withErrors(['assignment' => __("assignment.{$exception->reason}")]);
        }

        return back();
    }

    /**
     * 客先提出用の月次勤務表CSV (F-11)。アサイン期間内の日をすべて出力する。
     * 打刻のある日だけを出すと欠勤・有給の日が行ごと消え、客先が日数を突合できない。
     */
    public function report(
        Request $request,
        Assignment $assignment,
        AttendanceCalculator $calculator,
        AssignmentService $service,
    ): HttpResponse {
        $admin = $this->adminUser($request);

        $validated = $request->validate([
            'month' => ['required', 'string', 'regex:'.YearMonth::PATTERN],
        ]);
        $month = $validated['month'];

        $user = $assignment->user()->firstOrFail();
        $worked = $calculator->forMonth($user, $month)->days
            ->keyBy(fn (DailyAttendance $day) => $day->workDate);

        $rows = [['日付', '曜日', '出勤', '退勤', '休憩', '実働', '勤務場所', '備考']];
        $weekdays = ['日', '月', '火', '水', '木', '金', '土'];
        $totalMinutes = 0;
        $dayCount = 0;

        $cursor = CarbonImmutable::parse("{$month}-01", (string) config('attendance.timezone'));
        for ($end = $cursor->endOfMonth(); $cursor->lte($end); $cursor = $cursor->addDay()) {
            $date = $cursor->toDateString();
            if (! $assignment->coversDay($date)) {
                continue;
            }

            $dayCount++;
            $day = $worked->get($date);

            if ($day === null) {
                $rows[] = [$date, $weekdays[$cursor->dayOfWeek], '', '', '', '', '', ''];

                continue;
            }

            $totalMinutes += $day->actualMinutes;
            $rows[] = [
                $date,
                $weekdays[$cursor->dayOfWeek],
                $day->clockInAt?->format('H:i') ?? '',
                $day->incomplete ? '' : ($day->clockOutAt?->format('H:i') ?? ''),
                $day->incomplete ? '' : $this->hmm($day->breakMinutes),
                $day->incomplete ? '' : $this->hmm($day->actualMinutes),
                $day->workLocation->label(),
                $day->incomplete ? '退勤打刻なし' : '',
            ];
        }

        $rows[] = ['合計', '', '', '', '', $this->hmm($totalMinutes), '', ''];

        $service->auditWorkReportExport($admin, $assignment, $month, $dayCount);

        return response(Csv::build($rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"work_report_{$assignment->id}_{$month}.csv\"",
        ]);
    }

    private function hmm(int $minutes): string
    {
        return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function adminUser(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        abort_unless($user->isAdmin(), 403);

        return $user;
    }
}
