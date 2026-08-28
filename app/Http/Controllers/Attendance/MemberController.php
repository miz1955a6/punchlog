<?php

namespace App\Http\Controllers\Attendance;

use App\Domain\Attendance\MonthlyAttendance;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AttendanceCalculator;
use App\Support\YearMonth;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * メンバー一覧 (F-02)。ここから各メンバーの月次勤怠へ入る。
 * アラートに載っている社員しか辿れないと、平常時の部下の勤怠を確認できない。
 */
class MemberController extends Controller
{
    /** 打刻を一度に載せる人数の上限 (給与CSVと同じ扱い) */
    private const SUMMARY_CHUNK = 100;

    public function index(Request $request, AttendanceCalculator $calculator): Response
    {
        $user = $this->authenticatedUser($request);
        abort_if($user->role === Role::Employee, 403);

        $members = User::query()
            ->visibleTo($user)
            ->with('manager:id,name')
            ->orderBy('name')
            ->get();

        $month = YearMonth::current();
        // 名前だけの一覧では勤怠へ入る判断ができない。当月の実績を添える。
        // 打刻はまとめて取るが、管理者の一覧は退職者も含めて増え続けるため、
        // 給与CSVと同じく一度に全員分は載せない
        /** @var array<int, MonthlyAttendance> $summaries */
        $summaries = [];

        foreach ($members->chunk(self::SUMMARY_CHUNK) as $chunk) {
            $summaries += $calculator->forUsers($chunk, $month);
        }

        return Inertia::render('members/index', [
            'month' => $month,
            'members' => $members->map(fn (User $member) => [
                'id' => $member->id,
                'name' => $member->name,
                'role' => $member->role->value,
                'managerName' => $member->manager?->name,
                'active' => $member->isActive(),
                'self' => $member->is($user),
                'actualMinutes' => $summaries[$member->id]->actualMinutes,
                'overtimeMinutes' => $summaries[$member->id]->overtimeMinutes,
                'incompleteCount' => $summaries[$member->id]->incompleteCount,
            ])->values(),
        ]);
    }
}
