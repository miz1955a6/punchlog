<?php

namespace App\Http\Controllers\Attendance;

use App\Domain\Attendance\WorkDate;
use App\Enums\WorkLocation;
use App\Enums\WorkSessionState;
use App\Http\Controllers\Controller;
use App\Models\Punch;
use App\Services\PunchService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, PunchService $punchService): Response
    {
        $user = $this->authenticatedUser($request);
        $timezone = (string) config('attendance.timezone');

        $session = $punchService->latestSession($user);
        $state = $punchService->stateFor($session);
        $today = WorkDate::of(Carbon::now());
        // 既定の勤務場所は stale セッションからも継承する (PunchService と同じ規則)
        $defaultLocation = $session?->workLocation() ?? WorkLocation::Office;

        // 退勤漏れセッションが再出勤可能な状態なら、新しい勤務日として表示する
        // (前日分は F-10 アラート/修正申請で解消。ここで退勤を打つと約24時間の
        // 勤務が記録されてしまうため、UI からは新規出勤のみ提示する)
        $staleSessionDate = null;
        if ($session !== null && $punchService->canStartNewDay($session)) {
            $staleSessionDate = $session->workDate()->toDateString();
            $state = WorkSessionState::NotStarted;
            $session = null;
        }

        $workDate = $today;
        $punches = collect();

        // 表示対象: 進行中のセッション、今日の勤務日、または今日打刻したセッション
        // (日跨ぎ勤務を朝退勤した直後も打刻履歴を確認できる)
        if ($session !== null && (
            $session->isOpen()
            || $session->workDate()->toDateString() === $today
            || WorkDate::of($session->lastPunchedAt()) === $today
        )) {
            $workDate = $session->workDate()->toDateString();
            $punches = $session->punches()->map(fn (Punch $punch) => [
                'type' => $punch->type->value,
                'time' => $punch->punched_at->setTimezone($timezone)->format('H:i'),
                'workLocation' => $punch->work_location->value,
            ])->values();
        }

        return Inertia::render('dashboard', [
            'state' => $state->value,
            'workDate' => $workDate,
            'punches' => $punches,
            'staleSessionDate' => $staleSessionDate,
            'defaultLocation' => $defaultLocation->value,
        ]);
    }
}
