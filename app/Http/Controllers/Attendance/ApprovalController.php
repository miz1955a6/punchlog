<?php

namespace App\Http\Controllers\Attendance;

use App\Enums\CorrectionRequestStatus;
use App\Enums\Role;
use App\Exceptions\InvalidCorrection;
use App\Http\Controllers\Controller;
use App\Models\CorrectionRequest;
use App\Services\CorrectionRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ApprovalController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->authenticatedUser($request);
        abort_if($user->role === Role::Employee, 403);

        $pending = CorrectionRequest::query()
            ->where('status', CorrectionRequestStatus::Pending)
            // 表示範囲は F-02 の閲覧境界に従う: 上長=直属の部下のみ、管理者=全員。
            // 自分自身の申請は自己承認禁止のため常に除外する
            ->whereNot('user_id', $user->id)
            ->when(! $user->isAdmin(), function ($query) use ($user): void {
                $query->whereHas('user', fn ($subordinates) => $subordinates->where('manager_id', $user->id));
            })
            ->with('user:id,name')
            ->orderBy('created_at')
            // 同時刻の申請で並びが決まらなくなるのを防ぐ
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(fn (CorrectionRequest $item) => [
                'id' => $item->id,
                'userName' => $item->requester()->name,
                'workDate' => $item->work_date->toDateString(),
                'reason' => $item->reason,
                'before' => $item->before_punches,
                'after' => $item->after_punches,
                'createdAt' => $item->created_at?->toDateString(),
            ]);

        return Inertia::render('approvals/index', ['requests' => $pending]);
    }

    public function approve(Request $request, CorrectionRequest $correctionRequest, CorrectionRequestService $service): RedirectResponse
    {
        $this->authorize('review', $correctionRequest);

        try {
            $service->approve($this->authenticatedUser($request), $correctionRequest);
        } catch (InvalidCorrection $exception) {
            return back()->withErrors(['approval' => __("correction.{$exception->reason}")]);
        }

        return back();
    }

    public function reject(Request $request, CorrectionRequest $correctionRequest, CorrectionRequestService $service): RedirectResponse
    {
        $this->authorize('review', $correctionRequest);

        $validated = $request->validate([
            'comment' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $service->reject($this->authenticatedUser($request), $correctionRequest, $validated['comment']);
        } catch (InvalidCorrection $exception) {
            return back()->withErrors(['approval' => __("correction.{$exception->reason}")]);
        }

        return back();
    }
}
