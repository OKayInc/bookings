<?php

namespace App\Http\Controllers;

use App\Domain\Appointments\AppointmentLocationService;
use App\Domain\Staffing\StaffingService;
use App\Models\StaffingInvitation;
use Illuminate\Http\Request;
use RuntimeException;

class StaffingInvitationController extends Controller
{
    public function show(StaffingInvitation $staffingInvitation, string $token, StaffingService $service)
    {
        abort_unless($service->tokenMatches($staffingInvitation, $token), 404);
        abort_unless($staffingInvitation->status === 'pending' && $staffingInvitation->expires_at_utc?->isFuture(), 410, 'This invitation has expired or is no longer needed.');
        $staffingInvitation->load(['request.appointment.appointmentType', 'request.organization', 'resource']);
        $appointment = $staffingInvitation->request->appointment;
        // Only operational details are disclosed. Pending invitees do not get access
        // to customer questionnaires, payments, files or the full booking page.
        $location = app(AppointmentLocationService::class)->calendarLocation($appointment,
            $appointment->bookings()->whereNotIn('status', ['cancelled', 'declined'])->with('answers')->get());

        return response()->view('public.staffing-invitations.show', ['invitation' => $staffingInvitation, 'token' => $token, 'location' => $location])
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function respond(Request $request, StaffingInvitation $staffingInvitation, string $token, StaffingService $service)
    {
        abort_unless($service->tokenMatches($staffingInvitation, $token), 404);
        $data = $request->validate(['action' => ['required', 'in:accepted,declined'], 'response_note' => ['nullable', 'string', 'max:2000']]);
        try {
            $service->respond($staffingInvitation, $data['action'], $data['response_note'] ?? null, token: $token);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['invitation' => $exception->getMessage()]);
        }

        return response()->view('public.staffing-invitations.result', ['invitation' => $staffingInvitation->fresh()])
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
