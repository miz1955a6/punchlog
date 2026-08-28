<?php

namespace App\Http\Controllers\Attendance;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AttendanceCalculator;
use App\Support\AttendancePage;
use App\Support\YearMonth;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * メンバーの月次勤怠 (F-02)。上長は直属の部下、管理者は全社員を閲覧できる。
 * 閲覧のみで、他人の打刻や修正申請の作成はここからは行えない。
 */
class MemberAttendanceController extends Controller
{
    public function __invoke(Request $request, User $member, AttendanceCalculator $calculator): Response
    {
        $this->authorize('viewAttendance', $member);

        $month = $request->query('month');
        if (! YearMonth::isValid($month)) {
            $month = YearMonth::current();
        }

        return Inertia::render('attendance', [
            ...AttendancePage::props($calculator->forMonth($member, $month), $month),
            'member' => [
                'id' => $member->id,
                'name' => $member->name,
                'active' => $member->isActive(),
            ],
        ]);
    }
}
