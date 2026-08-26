<?php

use App\Http\Controllers\Attendance\AttendanceController;
use App\Http\Controllers\Attendance\DashboardController;
use App\Http\Controllers\Attendance\PunchController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::post('punch', [PunchController::class, 'store'])->name('punch.store');
    Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');
});

require __DIR__.'/settings.php';
