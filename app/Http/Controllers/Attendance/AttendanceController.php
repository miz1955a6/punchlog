<?php

namespace App\Http\Controllers\Attendance;

use App\Http\Controllers\Controller;
use App\Services\AttendanceCalculator;
use App\Support\AttendancePage;
use App\Support\YearMonth;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    public function index(Request $request, AttendanceCalculator $calculator): Response
    {
        // 不正値・配列クエリは現在月にフォールバックする (YearMonth に一元化)
        $month = $request->query('month');
        if (! YearMonth::isValid($month)) {
            $month = YearMonth::current();
        }

        $summary = $calculator->forMonth($this->authenticatedUser($request), $month);

        return Inertia::render('attendance', [
            ...AttendancePage::props($summary, $month),
            // 自分の勤怠。メンバー閲覧と同じ画面を使うため明示的に null を渡す
            'member' => null,
        ]);
    }
}
