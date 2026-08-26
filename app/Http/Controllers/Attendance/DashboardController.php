<?php

namespace App\Http\Controllers\Attendance;

use App\Domain\Attendance\WorkDate;
use App\Enums\WorkLocation;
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
        $today = WorkDate::of(Carbon::now());

        $workDate = $today;
        $punches = collect();

        // 表示対象は「現在のセッション」(日跨ぎ勤務中は前日の勤務日) か今日
        if ($session !== null && ($session->isOpen() || $session->workDate()->toDateString() === $today)) {
            $workDate = $session->workDate()->toDateString();
            $punches = $session->punches()->map(fn (Punch $punch) => [
                'type' => $punch->type->value,
                'time' => $punch->punched_at->setTimezone($timezone)->format('H:i'),
                'workLocation' => $punch->work_location->value,
            ])->values();
        }

        return Inertia::render('dashboard', [
            'state' => $punchService->currentState($user)->value,
            'workDate' => $workDate,
            'punches' => $punches,
            'defaultLocation' => ($session?->workLocation() ?? WorkLocation::Office)->value,
        ]);
    }
}
