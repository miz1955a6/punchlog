<?php

use App\Http\Controllers\Admin\AssignmentController;
use App\Http\Controllers\Admin\ClosingController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Attendance\AlertController;
use App\Http\Controllers\Attendance\ApprovalController;
use App\Http\Controllers\Attendance\AttendanceController;
use App\Http\Controllers\Attendance\CorrectionRequestController;
use App\Http\Controllers\Attendance\DashboardController;
use App\Http\Controllers\Attendance\MemberAttendanceController;
use App\Http\Controllers\Attendance\MemberController;
use App\Http\Controllers\Attendance\PunchController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::post('punch', [PunchController::class, 'store'])->name('punch.store');
    Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');

    Route::get('corrections', [CorrectionRequestController::class, 'index'])->name('corrections.index');
    Route::get('corrections/create', [CorrectionRequestController::class, 'create'])->name('corrections.create');
    Route::post('corrections', [CorrectionRequestController::class, 'store'])->name('corrections.store');

    // メンバー閲覧 (F-02)。一覧は閲覧境界で絞り、個別は UserPolicy::viewAttendance
    Route::get('members', [MemberController::class, 'index'])->name('members.index');
    Route::get('members/{member}/attendance', MemberAttendanceController::class)->name('members.attendance');

    Route::get('alerts', [AlertController::class, 'index'])->name('alerts.index');

    Route::get('approvals', [ApprovalController::class, 'index'])->name('approvals.index');
    Route::post('approvals/{correctionRequest}/approve', [ApprovalController::class, 'approve'])->name('approvals.approve');
    Route::post('approvals/{correctionRequest}/reject', [ApprovalController::class, 'reject'])->name('approvals.reject');

    Route::prefix('admin')->name('admin.')->group(function (): void {
        Route::get('closings', [ClosingController::class, 'index'])->name('closings.index');
        Route::post('closings/close', [ClosingController::class, 'close'])->name('closings.close');
        Route::post('closings/reopen', [ClosingController::class, 'reopen'])->name('closings.reopen');
        Route::get('closings/csv', [ClosingController::class, 'csv'])->name('closings.csv');

        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::patch('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
        Route::post('users/{user}/reactivate', [UserController::class, 'reactivate'])->name('users.reactivate');
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])
            ->middleware('throttle:6,1')
            ->name('users.resetPassword');

        Route::get('assignments', [AssignmentController::class, 'index'])->name('assignments.index');
        Route::post('assignments', [AssignmentController::class, 'store'])->name('assignments.store');
        Route::patch('assignments/{assignment}', [AssignmentController::class, 'update'])->name('assignments.update');
        Route::get('assignments/{assignment}/report', [AssignmentController::class, 'report'])->name('assignments.report');
    });
});

require __DIR__.'/settings.php';
