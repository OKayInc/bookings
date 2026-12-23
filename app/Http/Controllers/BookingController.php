<?php

namespace App\Http\Controllers;

use App\Domain\Bookings\BookingWorkflowService;
use App\Domain\Bookings\BookingCancellationService;
use App\Domain\Bookings\BookingRestorationService;
use App\Domain\Bookings\ResourceConfirmationService;
use App\Domain\Bookings\ContractSubmissionService;
use App\Domain\Bookings\BookingScheduleProposalService;
use App\Domain\Bookings\PublicBookingAvailabilityService;
use App\Domain\Bookings\EventAdmissionApprovalService;
use App\Domain\Conferences\ConferenceMeetingService;
use App\Domain\Tickets\TicketEventService;
use App\Enums\ContractReviewStatus;
use App\Enums\BookingStatus;
use App\Enums\BookingPaymentStatus;
use App\Enums\ResourceConfirmationStatus;
use App\Enums\EventAdmissionApprovalStatus;
use App\Exceptions\BookingRestorationException;
use App\Models\Booking;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\BookingContractFile;
use App\Models\BookingAnswerFile;
use App\Models\BookingContractSubmission;
use App\Models\ResourceConfirmation;
use App\Models\BookingScheduleProposal;
use App\Models\EventAdmissionApproval;
use App\Notifications\BookingAccessEmail;
use App\Support\Organizations\OrganizationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Carbon\CarbonImmutable;
use App\Rules\IanaTimezone;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BookingController extends Controller
{
    public function index(Request $request, OrganizationContext $context): View
    {
        $organization = $context->organization();
        $this->authorize('manageScheduling', $organization);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'appointment_type' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::enum(BookingStatus::class)],
            'payment_status' => ['nullable', Rule::enum(BookingPaymentStatus::class)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'sort' => ['nullable', Rule::in(['reference', 'appointment', 'client', 'date', 'status', 'payment', 'attendees'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $filters['q'] = trim($filters['q'] ?? '');
        $sort = $filters['sort'] ?? 'date';
        $direction = $filters['direction'] ?? ($sort === 'date' ? 'desc' : 'asc');
        $filters['sort'] = $sort;
        $filters['direction'] = $direction;

        $query = $organization->bookings()
            ->with(['appointmentType', 'appointment'])
            ->withCount(['scheduleProposals as schedule_warning_count' => fn ($query) => $query->where('warning_active', true)]);

        if ($filters['q'] !== '') {
            // Treat LIKE wildcards as literal characters in customer searches.
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%';
            $query->where(function ($search) use ($pattern): void {
                $search->whereRaw("bookings.reference LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("CONCAT(bookings.first_name, ' ', bookings.last_name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("bookings.email LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("bookings.phone LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('appointmentType', fn ($type) => $type->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]));
            });
        }
        if (! empty($filters['appointment_type'])) {
            $query->whereHas('appointmentType', fn ($type) => $type->whereUuid($filters['appointment_type']));
        }
        foreach (['status', 'payment_status'] as $field) {
            if (! empty($filters[$field])) {
                $query->where('bookings.'.$field, $filters[$field]);
            }
        }
        if (! empty($filters['date_from']) || ! empty($filters['date_to'])) {
            $query->whereHas('appointment', function ($appointment) use ($filters, $organization): void {
                if (! empty($filters['date_from'])) {
                    $appointment->where('starts_at_utc', '>=', CarbonImmutable::parse($filters['date_from'], $organization->timezone)->startOfDay()->utc());
                }
                if (! empty($filters['date_to'])) {
                    // Next local midnight includes the entire end date, including DST changes.
                    $appointment->where('starts_at_utc', '<', CarbonImmutable::parse($filters['date_to'], $organization->timezone)->startOfDay()->addDay()->utc());
                }
            });
        }

        match ($sort) {
            'date' => $query->orderBy(Appointment::select('starts_at_utc')->whereColumn('appointments.id', 'bookings.appointment_id'), $direction),
            'appointment' => $query->orderBy(AppointmentType::select('name')->whereColumn('appointment_types.id', 'bookings.appointment_type_id'), $direction),
            'client' => $query->orderBy('bookings.first_name', $direction)->orderBy('bookings.last_name', $direction),
            'reference' => $query->orderBy('bookings.reference', $direction),
            'status' => $query->orderBy('bookings.status', $direction),
            'payment' => $query->orderBy('bookings.payment_status', $direction),
            'attendees' => $query->orderBy('bookings.attendee_count', $direction),
        };
        // A unique tie-breaker keeps pagination stable when several rows share a value.
        $bookings = $query->orderBy('bookings.id', 'desc')->paginate(50)->appends($filters);
        $appointmentTypes = $organization->appointmentTypes()->orderBy('name')->get(['id', 'name']);

        return view('bookings.index', compact('bookings', 'organization', 'appointmentTypes', 'filters', 'sort', 'direction'));
    }

    public function show(Request $request, Booking $booking, OrganizationContext $context): View
    {
        $this->sameOrganization($booking, $context);
        $canManage = Gate::forUser($request->user())->allows('manageScheduling', $context->organization());
        $isAssignedStaff = $this->isAssignedStaff($booking, $request);
        abort_unless($canManage || $isAssignedStaff, 403);
        $canProposeScheduleChange = $canManage || $isAssignedStaff;
        app(BookingScheduleProposalService::class)->expireForBooking($booking);
        $booking->load(['organization.paymentSettings', 'appointmentType', 'appointment.resources.person', 'contact.accessEntries', 'outcome', 'attendees', 'tickets.attendee', 'tickets.checkedInBy', 'contractTemplate', 'contractSubmissions.files', 'contractSubmissions.reviewedBy', 'answers.files', 'priceLines', 'taxLines', 'resourceDeposits', 'resourceConfirmations.resource', 'resourceConfirmations.person', 'resourceConfirmations.respondedBy', 'eventAdmissionApprovals.coordinator', 'eventAdmissionApprovals.respondedBy', 'reschedules', 'scheduleProposals.proposedBy', 'scheduleProposals.hold', 'appointment.externalEvents.calendar.connection.resource', 'payments.refunds', 'refunds.requestedBy']);
        $refundAvailability = app(\App\Domain\Payments\PaymentRefundService::class)->availabilityForDisplay($booking);

        return view('bookings.show', [
            'booking' => $booking,
            'canManage' => $canManage,
            'canProposeScheduleChange' => $canProposeScheduleChange,
            'refundableDepositMinor' => $refundAvailability['deposit_minor'],
            'refundablePriceMinor' => $refundAvailability['price_minor'],
            'timezones' => \DateTimeZone::listIdentifiers(),
        ]);
    }

    public function overrideDeposit(Request $request, Booking $booking, OrganizationContext $context): RedirectResponse
    {
        $this->sameOrganization($booking, $context);
        $this->authorize('manageScheduling', $context->organization());
        $data = $request->validate([
            'override_global_deposit' => ['required', 'boolean'],
            'deposit_override' => ['exclude_unless:override_global_deposit,1', 'required', new \App\Rules\MoneyAmount($booking->currency, true)],
        ]);
        $amount = $request->boolean('override_global_deposit')
            ? app(\App\Domain\Money\MoneyService::class)->parse($data['deposit_override'], $booking->currency)
            : null;
        app(\App\Domain\Resources\BookingDepositOverrideService::class)->apply($booking, $amount, $request->user()->uuid);

        return back()->with('success', 'Booking deposit updated.');
    }

    public function respondEventAdmission(
        Request $request,
        Booking $booking,
        EventAdmissionApproval $approval,
        OrganizationContext $context,
        EventAdmissionApprovalService $service,
    ): RedirectResponse {
        $this->sameOrganization($booking, $context);
        $this->authorize('manageScheduling', $context->organization());
        abort_unless(hash_equals($approval->booking_id, $booking->getKey()), 404);
        $data = $request->validate([
            'action' => ['required', 'in:accepted,declined'],
            'response_note' => ['nullable', 'string', 'max:5000'],
        ]);
        try {
            $service->respond(
                $approval,
                EventAdmissionApprovalStatus::from($data['action']),
                $data['response_note'] ?? null,
                $request->user()->person,
            );
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['approval' => $exception->getMessage()]);
        }

        return back()->with('success', 'The admission request was '.$data['action'].'.');
    }

    public function reviewContract(
        Request $request,
        Booking $booking,
        BookingContractSubmission $submission,
        OrganizationContext $context,
        ContractSubmissionService $contracts,
        BookingWorkflowService $workflow,
    ): RedirectResponse {
        $this->sameOrganization($booking, $context);
        $this->authorize('manageScheduling', $context->organization());
        abort_unless(hash_equals($submission->booking_id, $booking->getKey()), 404);
        $latestSubmission = $booking->contractSubmissions()->first();
        abort_unless($latestSubmission !== null && $latestSubmission->is($submission), 409, 'Only the latest contract submission can be reviewed.');

        $data = $request->validate([
            'status' => ['required', 'in:approved,rejected'],
            'review_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $contracts->review($submission, ContractReviewStatus::from($data['status']), $request->user()->person, $data['review_notes'] ?? null);
        $workflow->refreshStatus($booking->fresh(['appointmentType', 'contractSubmissions']));

        $manageToken = Str::random(64);
        $booking->update(['manage_token_hash' => hash('sha256', $manageToken, true)]);
        $booking = $booking->fresh(['appointmentType']);
        Notification::route('mail', $booking->email)->notify(
            new BookingAccessEmail($booking, $manageToken, $data['status'] === 'approved'
                ? 'Your signed contract has been approved.'
                : 'Your signed contract needs to be resubmitted. Please review the notes in your booking.')
        );

        return back()->with('success', 'Contract review saved.');
    }

    public function respondConfirmation(
        Request $request,
        Booking $booking,
        ResourceConfirmation $confirmation,
        OrganizationContext $context,
        ResourceConfirmationService $confirmations,
        BookingWorkflowService $workflow,
    ): RedirectResponse {
        $this->sameOrganization($booking, $context);
        abort_unless(hash_equals($confirmation->booking_id, $booking->getKey()), 404);
        $canManage = Gate::forUser($request->user())->allows('manageScheduling', $context->organization());
        $isOwn = $confirmation->person_id !== null && hash_equals($confirmation->person_id, $request->user()->person_id);
        abort_unless($canManage || $isOwn, 403);

        $data = $request->validate([
            'action' => ['required', 'in:accepted,declined'],
            'response_note' => ['nullable', 'string', 'max:5000'],
        ]);

        try {
            $confirmations->respond(
                $confirmation,
                ResourceConfirmationStatus::from($data['action']),
                $data['response_note'] ?? null,
                $request->user()->person,
            );
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $workflow->refreshStatus($booking->fresh(['appointmentType', 'contractSubmissions', 'appointment.resources.person']));
        return back()->with('success', 'Staff response saved.');
    }

    public function remindConfirmation(
        Booking $booking,
        ResourceConfirmation $confirmation,
        OrganizationContext $context,
        ResourceConfirmationService $confirmations,
    ): RedirectResponse {
        $this->sameOrganization($booking, $context);
        $this->authorize('manageScheduling', $context->organization());
        abort_unless(hash_equals($confirmation->booking_id, $booking->getKey()), 404);
        try {
            $confirmations->sendReminder($confirmation);
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Confirmation reminder sent.');
    }

    public function cancel(
        Request $request,
        Booking $booking,
        OrganizationContext $context,
        BookingCancellationService $cancellations,
    ): RedirectResponse {
        $this->sameOrganization($booking, $context);
        $this->authorize('manageScheduling', $context->organization());
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:5000']]);
        try {
            $cancellations->cancelByStaff($booking->load('appointment'), $data['reason'] ?? null);
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Booking cancelled.');
    }

    public function restore(
        Request $request,
        Booking $booking,
        OrganizationContext $context,
        BookingRestorationService $restorations,
    ): RedirectResponse {
        $this->sameOrganization($booking, $context);
        $this->authorize('manageScheduling', $context->organization());

        try {
            $restored = $restorations->restore($booking, $request->user()->person);
        } catch (BookingRestorationException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('bookings.show', $restored)
            ->with('success', 'Booking restored · '.$restored->status->label());
    }

    public function retryConference(
        Booking $booking,
        OrganizationContext $context,
        ConferenceMeetingService $conferenceMeetings,
    ): RedirectResponse {
        $this->sameOrganization($booking, $context);
        $this->authorize('manageScheduling', $context->organization());
        abort_if($booking->appointment->meeting_provider === null, 404);

        $conferenceMeetings->safeSync($booking->appointment);
        $appointment = $booking->appointment->fresh();

        return back()->with(
            $appointment->meeting_status === 'ready' ? 'success' : 'error',
            $appointment->meeting_status === 'ready'
                ? 'Online meeting is ready.'
                : 'The meeting provider could not create a meeting. Review the provider error and organization settings.',
        );
    }

    public function scheduleProposalSlots(
        Request $request,
        Booking $booking,
        OrganizationContext $context,
        PublicBookingAvailabilityService $availability,
        TicketEventService $ticketEvents,
    ): JsonResponse {
        $this->sameOrganization($booking, $context);
        $this->assertCanPropose($request, $booking, $context);
        $data = $request->validate([
            'timezone' => ['required', 'string', new IanaTimezone],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        $booking->loadMissing(['appointmentType.organization', 'appointment']);
        $localDay = CarbonImmutable::parse($data['date'].' 00:00:00', $data['timezone'])->startOfDay();
        if ($localDay->lt(now($data['timezone'])->startOfDay())) {
            return response()->json(['message' => 'The selected date is in the past.'], 422);
        }

        $slots = array_values(array_filter($availability->slots(
            $booking->appointmentType,
            $localDay->utc(),
            $localDay->addDay()->utc(),
            (int) $booking->appointment->duration_value,
            $data['timezone'],
            (int) $booking->attendee_count,
            false,
        ), fn ($slot): bool => $slot->startsAtUtc->isFuture()
            && ! $slot->startsAtUtc->equalTo($booking->appointment->starts_at_utc)));

        return response()->json(['slots' => array_map(function ($slot) use ($booking, $data, $ticketEvents): array {
            $clientStart = $slot->startsAtUtc->setTimezone($data['timezone']);
            $clientEnd = $slot->endsAtUtc->setTimezone($data['timezone']);
            $orgStart = $slot->startsAtUtc->setTimezone($booking->organization->timezone);
            $orgEnd = $slot->endsAtUtc->setTimezone($booking->organization->timezone);
            $clientLabel = $clientStart->format('D, M j · g:i A').' – '.$clientEnd->format('g:i A');
            $organizationLabel = $orgStart->format('D, M j · g:i A').' – '.$orgEnd->format('g:i A');
            if ($booking->appointmentType->ticketing_enabled) {
                $event = $ticketEvents->appointmentAttributes($booking->appointmentType, $slot->startsAtUtc, $slot->endsAtUtc);
                $clientShowStart = $event['show_starts_at_utc']->setTimezone($data['timezone']);
                $clientShowEnd = $event['show_ends_at_utc']?->setTimezone($data['timezone']);
                $orgShowStart = $event['show_starts_at_utc']->setTimezone($booking->organization->timezone);
                $orgShowEnd = $event['show_ends_at_utc']?->setTimezone($booking->organization->timezone);
                $clientLabel = $clientStart->format('D, M j').' · Doors '.$clientStart->format('g:i A').' · Show '.$clientShowStart->format('g:i A').($clientShowEnd ? ' – '.$clientShowEnd->format('g:i A') : '');
                $organizationLabel = $orgStart->format('D, M j').' · Doors '.$orgStart->format('g:i A').' · Show '.$orgShowStart->format('g:i A').($orgShowEnd ? ' – '.$orgShowEnd->format('g:i A') : '');
            }
            return [
                'starts_at_utc' => $slot->startsAtUtc->toIso8601String(),
                'client_label' => $clientLabel,
                'organization_label' => $organizationLabel,
                'remaining_capacity' => $slot->remainingCapacity,
            ];
        }, $slots)]);
    }

    public function createScheduleProposal(
        Request $request,
        Booking $booking,
        OrganizationContext $context,
        BookingScheduleProposalService $proposals,
    ): RedirectResponse {
        $this->sameOrganization($booking, $context);
        $this->assertCanPropose($request, $booking, $context);
        $data = $request->validate([
            'timezone' => ['required', 'string', new IanaTimezone],
            'starts_at_utc' => ['required', 'date'],
            'expires_hours' => ['required', 'integer', 'min:1', 'max:'.max(1, (int) config('booking.schedule_proposal_max_ttl_hours', 168))],
            'reason' => ['nullable', 'string', 'max:5000'],
            'client_message' => ['nullable', 'string', 'max:5000'],
        ]);

        try {
            $proposals->create(
                $booking,
                $request->user()->person,
                CarbonImmutable::parse($data['starts_at_utc'])->utc(),
                $data['timezone'],
                (int) $data['expires_hours'],
                $data['reason'] ?? null,
                $data['client_message'] ?? null,
            );
        } catch (\RuntimeException|\InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Schedule-change proposal sent to the client. The proposed time is reserved until the proposal expires.');
    }

    public function withdrawScheduleProposal(
        Request $request,
        Booking $booking,
        BookingScheduleProposal $proposal,
        OrganizationContext $context,
        BookingScheduleProposalService $proposals,
    ): RedirectResponse {
        $this->sameOrganization($booking, $context);
        abort_unless(hash_equals($proposal->booking_id, $booking->getKey()), 404);
        $canManage = Gate::forUser($request->user())->allows('manageScheduling', $context->organization());
        $isProposer = $proposal->proposed_by_person_id !== null && hash_equals($proposal->proposed_by_person_id, $request->user()->person_id);
        abort_unless($canManage || $isProposer, 403);
        try {
            $proposals->withdraw($proposal);
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Schedule-change proposal withdrawn and its alternative-time hold released.');
    }

    public function signedFile(
        Booking $booking,
        BookingContractFile $file,
        OrganizationContext $context,
    ): StreamedResponse {
        $this->sameOrganization($booking, $context);
        $canManage = Gate::forUser(request()->user())->allows('manageScheduling', $context->organization());
        $isAssignedStaff = $this->isAssignedStaff($booking, request());
        abort_unless($canManage || $isAssignedStaff, 403);
        $file->loadMissing('submission');
        abort_unless(hash_equals($file->submission->booking_id, $booking->getKey()), 404);
        abort_unless(Storage::disk($file->disk)->exists($file->path), 404);

        return Storage::disk($file->disk)->download($file->path, $file->original_name);
    }


    public function answerFile(Booking $booking, BookingAnswerFile $file, OrganizationContext $context): StreamedResponse
    {
        $this->sameOrganization($booking, $context);
        $canManage = Gate::forUser(request()->user())->allows('manageScheduling', $context->organization());
        $isAssignedStaff = $this->isAssignedStaff($booking, request());
        abort_unless($canManage || $isAssignedStaff, 403);
        abort_unless(hash_equals($file->booking_id, $booking->getKey()), 404);
        abort_unless(Storage::disk($file->disk)->exists($file->path), 404);
        return Storage::disk($file->disk)->download($file->path, $file->original_name);
    }

    private function isAssignedStaff(Booking $booking, Request $request): bool
    {
        return $booking->appointment()
            ->whereHas('resources', fn ($query) => $query->where('resources.person_id', $request->user()->person_id))
            ->exists();
    }

    private function assertCanPropose(Request $request, Booking $booking, OrganizationContext $context): void
    {
        $canManage = Gate::forUser($request->user())->allows('manageScheduling', $context->organization());
        $isAssignedStaff = $this->isAssignedStaff($booking, $request);
        abort_unless($canManage || $isAssignedStaff, 403);
    }

    private function sameOrganization(Booking $booking, OrganizationContext $context): void
    {
        abort_unless(hash_equals($booking->organization_id, $context->organization()->getKey()), 404);
    }
}

