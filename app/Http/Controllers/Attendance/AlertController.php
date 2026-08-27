<?php

namespace App\Http\Controllers\Attendance;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Services\AlertService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AlertController extends Controller
{
    public function index(Request $request, AlertService $service): Response
    {
        $user = $this->authenticatedUser($request);
        abort_if($user->role === Role::Employee, 403);

        return Inertia::render('alerts/index', $service->forViewer($user));
    }
}
