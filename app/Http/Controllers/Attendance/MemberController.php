<?php

namespace App\Http\Controllers\Attendance;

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
        // 名前だけの一覧では勤怠へ入る判断ができない。当月の実績を添える
        // (打刻の取得はまとめて1クエリ)
        $summaries = $calculator->forUsers($members, $month);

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
