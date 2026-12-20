<?php

use App\Http\Controllers\BookingStaffingController;
use App\Http\Controllers\StaffingInvitationController;
use Illuminate\Support\Facades\Route;

Route::get('/staffing-invitation/{staffingInvitation}/{token}', [StaffingInvitationController::class, 'show'])
    ->whereUuid('staffingInvitation')->middleware('throttle:60,1')->name('public.staffing-invitations.show');
Route::post('/staffing-invitation/{staffingInvitation}/{token}', [StaffingInvitationController::class, 'respond'])
    ->whereUuid('staffingInvitation')->middleware('throttle:20,1')->name('public.staffing-invitations.respond');

Route::middleware(['auth', 'verified', 'organization'])->group(function (): void {
    Route::get('/bookings/{booking}/staffing', [BookingStaffingController::class, 'show'])->whereUuid('booking')->name('bookings.staffing.show');
    Route::post('/bookings/{booking}/staffing', [BookingStaffingController::class, 'store'])->whereUuid('booking')->name('bookings.staffing.store');
    Route::post('/bookings/{booking}/staffing/{staffingRequest}/invite', [BookingStaffingController::class, 'invite'])
        ->whereUuid(['booking', 'staffingRequest'])->middleware('throttle:30,1')->name('bookings.staffing.invite');
    Route::post('/bookings/{booking}/staffing/{staffingRequest}/pause', [BookingStaffingController::class, 'pause'])
        ->whereUuid(['booking', 'staffingRequest'])->name('bookings.staffing.pause');
    Route::post('/bookings/{booking}/staffing-invitations/{staffingInvitation}/withdraw', [BookingStaffingController::class, 'withdraw'])
        ->whereUuid(['booking', 'staffingInvitation'])->name('bookings.staffing.withdraw');
});
