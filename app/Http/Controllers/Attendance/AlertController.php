<?php

namespace App\Http\Controllers\Attendance;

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
        // 許可リストで判定する。「employee 以外は許可」の拒否リストにすると、
        // Role に権限の低いケースを追加した瞬間に無変更で閲覧できてしまう
        abort_unless($user->isAdmin() || $user->isManager(), 403);

        return Inertia::render('alerts/index', $service->forViewer($user));
    }
}
