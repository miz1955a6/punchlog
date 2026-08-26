<?php

namespace App\Http\Controllers\Attendance;

use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Exceptions\InvalidPunch;
use App\Http\Controllers\Controller;
use App\Services\PunchService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PunchController extends Controller
{
    public function store(Request $request, PunchService $punchService): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::enum(PunchType::class)],
            'work_location' => ['nullable', Rule::enum(WorkLocation::class)],
        ]);

        try {
            $punchService->punch(
                $this->authenticatedUser($request),
                PunchType::from($validated['type']),
                isset($validated['work_location']) ? WorkLocation::from($validated['work_location']) : null,
            );
        } catch (InvalidPunch $exception) {
            return back()->withErrors(['punch' => __("punch.{$exception->reason}")]);
        }

        return back();
    }
}
