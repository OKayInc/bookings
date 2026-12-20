<?php

namespace App\Http\Controllers;

use App\Domain\Staffing\StaffingService;
use App\Models\Booking;
use App\Models\Resource;
use App\Models\ResourceGroup;
use App\Models\StaffingInvitation;
use App\Models\StaffingRequest;
use App\Support\Organizations\OrganizationContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

class BookingStaffingController extends Controller
{
    public function show(Booking $booking, OrganizationContext $context): View
    {
        $this->authorizeBooking($booking, $context);
        $booking->load(['appointmentType', 'appointment.staffingRequests.invitations.resource', 'appointment.staffingRequests.invitations.person']);
        $groups = ResourceGroup::query()->where('organization_id', $booking->organization_id)->where('is_active', true)
            ->with(['members' => fn ($query) => $query->where('is_active', true)->where('type', 'person')
                ->whereNotNull('person_id')->whereHas('organizations', fn ($orgs) => $orgs->where('organizations.id', $booking->organization_id))
                ->with('person')->orderByPivot('priority')->orderBy('resources.name')])->orderBy('name')->get();

        return view('bookings.staffing', compact('booking', 'groups'));
    }

    public function store(Request $request, Booking $booking, OrganizationContext $context, StaffingService $service): RedirectResponse
    {
        $this->authorizeBooking($booking, $context);
        $data = $request->validate([
            'group_uuid' => ['required', 'uuid'], 'minimum_staff' => ['required', 'integer', 'min:0', 'max:100'],
            'desired_staff' => ['required', 'integer', 'min:1', 'max:100', 'gte:minimum_staff'],
        ]);
        $group = ResourceGroup::query()->where('organization_id', $booking->organization_id)->whereUuid($data['group_uuid'])->firstOrFail();
        try {
            $service->openForAppointment($booking->appointment, $group, (int) $data['minimum_staff'], (int) $data['desired_staff'], $request->user()->person);
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['staffing' => $exception->getMessage()]);
        }

        return back()->with('success', 'Staffing request added to this appointment. Other appointments and appointment-type settings are unchanged.');
    }

    public function invite(Request $request, Booking $booking, StaffingRequest $staffingRequest, OrganizationContext $context, StaffingService $service): RedirectResponse
    {
        $this->authorizeRequest($booking, $staffingRequest, $context);
        $data = $request->validate(['resource_uuid' => ['required', 'uuid']]);
        $resource = $staffingRequest->group->members()->whereUuid($data['resource_uuid'])->firstOrFail();
        try {
            $service->invite($staffingRequest, $resource, $request->user()->person);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['staffing' => $exception->getMessage()]);
        }

        return back()->with('success', 'Invitation queued. The resource is assigned only after accepting.');
    }

    public function pause(Request $request, Booking $booking, StaffingRequest $staffingRequest, OrganizationContext $context, StaffingService $service): RedirectResponse
    {
        $this->authorizeRequest($booking, $staffingRequest, $context);
        $request->validate(['paused' => ['required', 'boolean']]);
        try {
            $service->setPaused($staffingRequest, $request->boolean('paused'));
        } catch (RuntimeException $exception) {
            return back()->withErrors(['staffing' => $exception->getMessage()]);
        }

        return back()->with('success', $request->boolean('paused') ? 'Automatic invitations paused. Existing invitations can still be answered.' : 'Automatic invitations resumed.');
    }

    public function withdraw(Booking $booking, StaffingInvitation $staffingInvitation, OrganizationContext $context, StaffingService $service): RedirectResponse
    {
        $this->authorizeRequest($booking, $staffingInvitation->request, $context);
        try {
            $service->withdraw($staffingInvitation);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['staffing' => $exception->getMessage()]);
        }

        return back()->with('success', 'Invitation withdrawn. The old response link no longer works.');
    }

    private function authorizeBooking(Booking $booking, OrganizationContext $context): void
    {
        abort_unless(hash_equals($booking->organization_id, $context->organization()->getKey()), 404);
        $this->authorize('manageScheduling', $context->organization());
    }

    private function authorizeRequest(Booking $booking, StaffingRequest $request, OrganizationContext $context): void
    {
        $this->authorizeBooking($booking, $context);
        abort_unless(hash_equals($request->appointment_id, $booking->appointment_id)
            && hash_equals($request->organization_id, $booking->organization_id), 404);
        abort_if(in_array($booking->status->value, ['cancelled', 'declined'], true), 409, 'Use an active booking for this appointment.');
    }
}
