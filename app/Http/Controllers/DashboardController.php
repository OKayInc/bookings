<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\OrganizationStartupChecklist;
use App\Enums\AppointmentStatus;
use App\Enums\BookingPaymentStatus;
use App\Enums\BookingStatus;
use App\Models\Organization;
use App\Support\Organizations\OrganizationContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, OrganizationContext $context, OrganizationStartupChecklist $checklist): View
    {
        $organization = $context->organization();
        $rangeOptions = [
            'today' => 'Today',
            'tomorrow' => 'Today and tomorrow',
            'week' => 'From today to 1 week',
            'month' => 'From today to next month',
            'all' => 'All',
        ];
        $pageSizeOptions = [10, 25, 50, 100];
        $filters = $request->validate([
            'range' => ['sometimes', 'required', 'string', Rule::in(array_keys($rangeOptions))],
            'per_page' => ['sometimes', 'required', 'integer', Rule::in($pageSizeOptions)],
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'payment_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
        ]);
        $range = $filters['range'] ?? 'week';
        $perPage = (int) ($filters['per_page'] ?? 10);
        $now = CarbonImmutable::now($organization->timezone);
        $today = $now->startOfDay();
        // Calendar arithmetic in the organization timezone preserves DST boundaries.
        $rangeEnd = match ($range) {
            'today' => $today->addDay(),
            'tomorrow' => $today->addDays(2),
            'week' => $today->addWeek(),
            'month' => $today->addMonthNoOverflow(),
            'all' => null,
        };
        $canManageBookings = $request->user()->can('manageScheduling', $organization);
        $query = $organization->bookings()
            ->select('bookings.*')
            ->join('appointments', 'appointments.id', '=', 'bookings.appointment_id')
            ->where('appointments.organization_id', $organization->getKey())
            // Include events already in progress, including overnight events.
            ->where('appointments.ends_at_utc', '>', $now->utc())
            ->when($rangeEnd, fn ($query) => $query->where('appointments.starts_at_utc', '<', $rangeEnd->utc()))
            ->with(['appointmentType', 'appointment'])
            ->withCount(['scheduleProposals as schedule_warning_count' => fn ($query) => $query->where('warning_active', true)])
            ->orderBy('appointments.starts_at_utc')
            ->orderBy('bookings.reference');

        // Match BookingController::show: employees may view assigned bookings only.
        if (! $canManageBookings) {
            $query->whereHas('appointment.resources', fn ($query) => $query->where('resources.person_id', $request->user()->person_id));
        }

        $pagination = $filters + ['range' => $range, 'per_page' => $perPage];
        $upcomingBookings = $query->paginate($perPage)->appends($pagination);
        // A payment deadline can pass well before the appointment enters the selected range.
        $overduePayments = $canManageBookings
            ? $this->overduePayments($organization, $now->utc())->appends($pagination)->fragment('overdue-payments')
            : null;
        $organization->loadCount(['resources', 'appointmentTypes', 'memberships']);
        $staffingWarnings = $canManageBookings
            ? \App\Models\StaffingRequest::query()->where('organization_id', $organization->getKey())
                ->where('status', 'action_required')->whereNull('closed_at_utc')->where('starts_at_utc', '>', $now->utc())
                ->whereHas('appointment', fn ($query) => $query->where('status', AppointmentStatus::Scheduled->value)
                    ->whereHas('bookings', fn ($bookings) => $bookings->whereNotIn('status', ['cancelled', 'declined'])))
                ->with(['appointment.bookings' => fn ($query) => $query->whereNotIn('status', ['cancelled', 'declined'])->orderBy('id')])
                ->withCount(['invitations as accepted_count' => fn ($query) => $query->where('status', 'accepted')])
                ->orderBy('starts_at_utc')->limit(10)->get()
            : collect();

        return view('dashboard', [
            'staffingWarnings' => $staffingWarnings,
            'organization' => $organization,
            'upcomingBookings' => $upcomingBookings,
            'overduePayments' => $overduePayments,
            'canManageBookings' => $canManageBookings,
            'startupChecklist' => $canManageBookings
                ? $checklist->forOrganization($organization, $request->user()->can('update', $organization))
                : null,
            'rangeOptions' => $rangeOptions,
            'pageSizeOptions' => $pageSizeOptions,
            'range' => $range,
            'perPage' => $perPage,
            'now' => $now,
            'rangeEnd' => $rangeEnd,
            'resourceCount' => $organization->resources_count,
            'appointmentTypeCount' => $organization->appointment_types_count,
            'memberCount' => $organization->memberships_count,
        ]);
    }

    private function overduePayments(Organization $organization, CarbonImmutable $now): LengthAwarePaginator
    {
        return $organization->bookings()
            ->select([
                'bookings.id', 'bookings.reference', 'bookings.first_name', 'bookings.last_name',
                'bookings.expires_at_utc', 'bookings.currency', 'bookings.initial_payment_due_minor',
                'bookings.price_minor', 'bookings.paid_minor', 'bookings.refunded_minor', 'bookings.deposit_refunded_minor',
                'appointments.starts_at_utc',
            ])
            ->join('appointments', 'appointments.id', '=', 'bookings.appointment_id')
            ->withCasts(['starts_at_utc' => 'immutable_datetime'])
            ->where('appointments.organization_id', $organization->getKey())
            ->where('appointments.status', AppointmentStatus::Scheduled->value)
            ->where('bookings.status', BookingStatus::PendingPayment->value)
            ->where('bookings.expires_at_utc', '<=', $now)
            ->where('bookings.payment_status', '!=', BookingPaymentStatus::Paid->value)
            // A waived service may still require a deposit. Only fall back to the full
            // price for older bookings without an initial payment snapshot or waiver.
            ->whereRaw('bookings.price_minor + bookings.refunded_minor > bookings.paid_minor + bookings.deposit_refunded_minor')
            ->where(fn ($query) => $query->where(fn ($legacy) => $legacy->where('bookings.initial_payment_due_minor', 0)
                    ->where('bookings.payment_exempt', false)
                    ->where('bookings.payment_status', '!=', BookingPaymentStatus::Waived->value))
                ->orWhereRaw('bookings.initial_payment_due_minor + bookings.refunded_minor > bookings.paid_minor + bookings.deposit_refunded_minor'))
            ->where(fn ($query) => $query->whereNull('bookings.offline_payment_selected_at_utc')
                ->orWhereColumn('bookings.paid_minor', '<=', 'bookings.refunded_minor'))
            ->whereNull('bookings.balance_followup_closed_at_utc')
            ->where(fn ($query) => $query->whereNull('bookings.balance_followup_at_utc')
                ->orWhere('bookings.balance_followup_at_utc', '<=', $now))
            ->orderBy('bookings.expires_at_utc')
            ->orderBy('bookings.reference')
            ->paginate(5, pageName: 'payment_page');
    }
}
