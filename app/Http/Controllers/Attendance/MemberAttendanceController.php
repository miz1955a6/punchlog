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
        // 権限がなければ 403 を返す (存在しない ID は 404)。アカウントの存在自体は
        // 50名規模の社内では秘密ではなく、他の管理画面も 403 で揃えているため、
        // 列挙対策で 404 に寄せることはしない
        $this->authorize('viewAttendance', $member);

        $month = $request->query('month');
        if (! YearMonth::isValid($month)) {
            $month = YearMonth::current();
        }

        // 自分自身を開いた場合は「自分の勤怠」として描く。member を入れると
        // 画面が閲覧専用になり、修正申請への導線 (F-10 の要求) が消える
        $isSelf = $member->is($this->authenticatedUser($request));

        return Inertia::render('attendance', [
            ...AttendancePage::props($calculator->forMonth($member, $month), $month),
            'member' => $isSelf ? null : [
                'id' => $member->id,
                'name' => $member->name,
                'active' => $member->isActive(),
            ],
        ]);
    }
}
