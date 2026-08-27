<?php

namespace App\Http\Controllers\Attendance;

use App\Domain\Attendance\WorkDate;
use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Exceptions\InvalidCorrection;
use App\Http\Controllers\Controller;
use App\Models\CorrectionRequest;
use App\Services\CorrectionRequestService;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CorrectionRequestController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->authenticatedUser($request);

        $requests = CorrectionRequest::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (CorrectionRequest $item) => [
                'id' => $item->id,
                'workDate' => $item->work_date->toDateString(),
                'status' => $item->status->value,
                'reason' => $item->reason,
                'reviewComment' => $item->review_comment,
            ]);

        return Inertia::render('corrections/index', ['requests' => $requests]);
    }

    public function create(Request $request, CorrectionRequestService $service): Response
    {
        $user = $this->authenticatedUser($request);

        $date = $request->query('date');
        $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            $date = WorkDate::of(Carbon::now());
        }

        return Inertia::render('corrections/create', [
            'workDate' => $date,
            'current' => $service->snapshot($user, $date),
        ]);
    }

    public function store(Request $request, CorrectionRequestService $service): RedirectResponse
    {
        $validated = $request->validate([
            'work_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:1000'],
            'punches' => ['present', 'array', 'max:20'],
            'punches.*.type' => ['required', Rule::enum(PunchType::class)],
            'punches.*.punched_at' => ['required', 'date_format:Y-m-d H:i'],
            'punches.*.work_location' => ['required', Rule::enum(WorkLocation::class)],
        ]);

        try {
            $service->submit(
                $this->authenticatedUser($request),
                $validated['work_date'],
                $validated['punches'],
                $validated['reason'],
            );
        } catch (InvalidCorrection $exception) {
            return back()->withErrors(['correction' => __("correction.{$exception->reason}")]);
        }

        return to_route('corrections.index');
    }
}
