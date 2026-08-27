<?php

use App\Http\Controllers\Admin\ClosingController;
use App\Http\Controllers\Attendance\ApprovalController;
use App\Http\Controllers\Attendance\AttendanceController;
use App\Http\Controllers\Attendance\CorrectionRequestController;
use App\Http\Controllers\Attendance\DashboardController;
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

    Route::get('approvals', [ApprovalController::class, 'index'])->name('approvals.index');
    Route::post('approvals/{correctionRequest}/approve', [ApprovalController::class, 'approve'])->name('approvals.approve');
    Route::post('approvals/{correctionRequest}/reject', [ApprovalController::class, 'reject'])->name('approvals.reject');

    Route::prefix('admin')->name('admin.')->group(function (): void {
        Route::get('closings', [ClosingController::class, 'index'])->name('closings.index');
        Route::post('closings/close', [ClosingController::class, 'close'])->name('closings.close');
        Route::post('closings/reopen', [ClosingController::class, 'reopen'])->name('closings.reopen');
        Route::get('closings/csv', [ClosingController::class, 'csv'])->name('closings.csv');
    });
});

require __DIR__.'/settings.php';
