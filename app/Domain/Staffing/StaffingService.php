<?php

namespace App\Domain\Staffing;

use App\Domain\Bookings\BookingWorkflowService;
use App\Domain\Calendars\CalendarSyncService;
use App\Enums\AppointmentStatus;
use App\Exceptions\StaffingUnavailableException;
use App\Jobs\ProcessStaffingRequest;
use App\Models\Appointment;
use App\Models\AppointmentTypeStaffingGroup;
use App\Models\Booking;
use App\Models\Person;
use App\Models\Resource;
use App\Models\ResourceConfirmation;
use App\Models\ResourceGroup;
use App\Models\StaffingInvitation;
use App\Models\StaffingRequest;
use App\Notifications\StaffingInvitationEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;

/** Session-level staffing. Legacy resource confirmations are never converted. */
class StaffingService
{
    public function __construct(
        private readonly StaffingAvailabilityService $availability,
        private readonly CalendarSyncService $calendars,
    ) {}

    /** Called explicitly by creation, never lazily when viewing/refreshing a booking. */
    public function snapshot(Appointment $appointment): void
    {
        DB::transaction(function () use ($appointment): void {
            $locked = Appointment::query()->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->staffing_snapshotted_at_utc !== null) {
                return;
            }
            foreach (AppointmentTypeStaffingGroup::query()->where('appointment_type_id', $locked->appointment_type_id)
                ->with(['group', 'initialResources'])->orderBy('id')->get() as $rule) {
                if (! $rule->group->is_active) {
                    continue;
                }
                $request = $this->createRequest($locked, $rule->group, $rule->minimum_staff, $rule->desired_staff,
                    ['legacy_replacement_group' => $rule->legacy_replacement_group]);
                $this->snapshotConfiguredCandidates($request, $rule->initialResources->modelKeys());
            }
            $locked->update(['staffing_snapshotted_at_utc' => now('UTC')]);
        }, 3);
    }

    /** A changed time requires fresh consent and keeps the original requirements. */
    public function snapshotForReschedule(Appointment $from, Appointment $to): void
    {
        if ($to->staffing_snapshotted_at_utc !== null) {
            return;
        }
        foreach ($from->staffingRequests()->with(['group', 'invitations'])->get() as $original) {
            $request = $this->createRequest($to, $original->group, $original->minimum_staff, $original->desired_staff, [
                'group_name' => $original->group_name,
                'escalation_mode' => $original->escalation_mode,
                'response_timeout_minutes' => $original->response_timeout_minutes,
                'cutoff_minutes' => $original->cutoff_minutes,
                'max_invitations' => $original->max_invitations,
                'automatic_paused' => $original->automatic_paused,
                'legacy_replacement_group' => $original->legacy_replacement_group,
            ]);
            $this->snapshotConfiguredCandidates($request, $original->invitations->where('origin', 'configured')->pluck('resource_id')->all());
            foreach ($original->invitations->where('status', 'accepted')->where('origin', 'on_demand') as $prior) {
                // Reoffer the new time; do not carry over consent or reserve this resource.
                if (! $request->invitations()->where('resource_id', $prior->resource_id)->exists()) {
                    $request->invitations()->create([
                        'resource_id' => $prior->resource_id, 'person_id' => $prior->person_id,
                        'origin' => 'on_demand', 'status' => 'waiting', 'owns_allocation' => false,
                    ]);
                }
            }
        }
        $to->update(['staffing_snapshotted_at_utc' => now('UTC')]);
    }

    /** Joining an existing session must neither lose requirements nor change its bookings. */
    public function assertCompatibleSession(Appointment $from, Appointment $to): void
    {
        $signature = fn (Appointment $appointment): array => $appointment->staffingRequests()
            ->orderBy('resource_group_id')->get()->map(fn (StaffingRequest $request): array => [
                bin2hex($request->resource_group_id), $request->minimum_staff, $request->desired_staff,
            ])->all();
        if ($signature($from) !== $signature($to)) {
            throw new RuntimeException('That existing session uses different staffing requirements. Choose another time.');
        }
    }

    /** Explicit, booking-specific opt-in for an existing appointment. */
    public function openForAppointment(Appointment $appointment, ResourceGroup $group, int $minimum, int $desired, ?Person $actor = null): StaffingRequest
    {
        $request = DB::transaction(function () use ($appointment, $group, $minimum, $desired): StaffingRequest {
            $locked = Appointment::query()->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();
            $this->assertActiveAppointment($locked);
            $group = ResourceGroup::query()->whereKey($group->getKey())->firstOrFail();
            if (! hash_equals($group->organization_id, $locked->organization_id) || ! $group->is_active) {
                throw new RuntimeException('Choose an active resource group from this organization.');
            }
            if ($minimum < 0 || $desired < 1 || $minimum > $desired || $desired > 100) {
                throw new RuntimeException('Minimum staffing must be between zero and the desired count (1–100).');
            }
            if ($locked->staffingRequests()->where('resource_group_id', $group->getKey())->exists()) {
                throw new RuntimeException('This appointment already has a staffing request for that group.');
            }

            return $this->createRequest($locked, $group, $minimum, $desired);
        }, 3);
        $this->refreshBookings($appointment);

        return $request->fresh();
    }

    /** The workflow calls this only after email, contract and admission prerequisites. */
    public function activateForBooking(Booking $booking): void
    {
        if (! $booking->appointment->staffingRequests()->exists()) {
            return;
        }
        DB::transaction(function () use ($booking): void {
            $appointment = Appointment::query()->whereKey($booking->appointment_id)->lockForUpdate()->firstOrFail();
            if ($appointment->status !== AppointmentStatus::Scheduled || $appointment->starts_at_utc->isPast()) {
                return;
            }
            foreach ($appointment->staffingRequests()->lockForUpdate()->get() as $request) {
                // Restoring a cancelled booking reopens the demand, not old private links.
                if ($request->closed_at_utc !== null && $this->sameTime($request, $appointment)) {
                    $request->update(['closed_at_utc' => null, 'status' => 'action_required']);
                } elseif ($request->activated_at_utc !== null) {
                    continue;
                }
                $request->update(['activated_at_utc' => now('UTC')]);
                foreach ($request->invitations()->where('status', 'waiting')->get() as $invitation) {
                    try {
                        $resource = $invitation->resource;
                        $this->assertMember($request, $resource);
                        if ($resource->person_id !== $invitation->person_id) {
                            throw new StaffingUnavailableException('The person linked to this resource has changed.');
                        }
                        if ($invitation->origin === 'on_demand') {
                            $this->availability->assertAvailable($resource, $appointment);
                        } else {
                            $this->availability->assertEligible($resource, $appointment);
                        }
                        $this->send($invitation, false);
                    } catch (StaffingUnavailableException $exception) {
                        $this->finish($invitation, 'unavailable', $exception->getMessage());
                        $this->release($invitation, $appointment);
                    }
                }
                $this->updateState($request);
                $this->queue($request);
            }
        }, 3);
    }

    public function hasRequiredPending(Booking $booking): bool
    {
        foreach (StaffingRequest::query()->where('appointment_id', $booking->appointment_id)->where('minimum_staff', '>', 0)->get() as $request) {
            if ($request->filledCount() < $request->minimum_staff) {
                return true;
            }
        }

        return false;
    }

    /** Prevent duplicate legacy confirmations and ordinary assignment notices. */
    public function managedResourceIds(Appointment $appointment): array
    {
        return StaffingInvitation::query()->whereHas('request', fn ($query) => $query->where('appointment_id', $appointment->getKey()))
            ->pluck('resource_id')->unique()->all();
    }

    public function invite(StaffingRequest $request, Resource $resource, ?Person $invitedBy = null): StaffingInvitation
    {
        return DB::transaction(function () use ($request, $resource, $invitedBy): StaffingInvitation {
            [$appointment, $locked] = $this->lockRequest($request);
            $this->assertOpen($locked, $appointment);
            $this->assertCanInvite($locked, $resource, $appointment);
            $invitation = $this->newInvitation($locked, $resource, $invitedBy);
            $this->send($invitation, false);
            $this->updateState($locked);

            return $invitation->fresh();
        }, 3);
    }

    public function respond(StaffingInvitation $invitation, string $action, ?string $note = null, ?Person $responder = null, ?string $token = null): void
    {
        if (! in_array($action, ['accepted', 'declined'], true)) {
            throw new RuntimeException('Choose accept or decline.');
        }
        $invitation->loadMissing(['request', 'resource']);
        $requestReference = $invitation->request;
        $resourceReference = $invitation->resource;
        $appointment = DB::transaction(function () use ($invitation, $action, $note, $token, $requestReference, $resourceReference): Appointment {
            // Locking reads precede resource acquisition: avoid a stale repeatable-read
            // snapshot while waiting for a concurrent booking to allocate the person.
            [$appointment, $request] = $this->lockRequest($requestReference);
            $locked = StaffingInvitation::query()->whereKey($invitation->getKey())->lockForUpdate()->firstOrFail();
            $resource = $this->availability->lockResource($resourceReference);
            $this->assertOpen($request, $appointment);
            if ($locked->status !== 'pending' || $locked->expires_at_utc === null || $locked->expires_at_utc->lte(now('UTC'))) {
                throw new RuntimeException('This invitation has expired or has already been answered.');
            }
            if ($token !== null && ! $this->tokenMatches($locked, $token)) {
                throw new RuntimeException('This response link is no longer valid.');
            }
            if ($action === 'accepted') {
                $this->assertMember($request, $resource);
                if ($locked->person_id !== $resource->person_id) {
                    throw new StaffingUnavailableException('The person linked to this resource changed. Request a new invitation.');
                }
                if ($request->vacancies() < 1) {
                    throw new RuntimeException('The desired staffing for this group is already filled.');
                }
                $this->assertPersonNotAssigned($request, $resource, $appointment, $locked);
                if ($locked->owns_allocation) {
                    $this->availability->assertEligible($resource, $appointment);
                    if (! $appointment->resources()->whereKey($resource->getKey())->exists()) {
                        throw new StaffingUnavailableException('The original resource reservation is no longer available.');
                    }
                } else {
                    $this->availability->assertAvailable($resource, $appointment);
                    $appointment->resources()->attach($resource->getKey(), [
                        'is_required' => $request->minimum_staff > 0,
                        'replacement_group' => $request->legacy_replacement_group,
                        'quantity_reserved' => 1,
                    ]);
                    $locked->owns_allocation = true;
                }
                $this->finish($locked, 'accepted', $note);
                if ($request->vacancies() === 0) {
                    foreach ($request->invitations()->whereIn('status', ['waiting', 'pending'])->get() as $other) {
                        $this->finish($other, 'superseded');
                        $this->release($other, $appointment);
                    }
                }
            } else {
                $this->finish($locked, 'declined', $note);
                $this->release($locked, $appointment);
            }
            $this->updateState($request);
            $this->queue($request);

            return $appointment;
        }, 3);
        $this->calendars->safeSyncAppointment($appointment->fresh());
        $this->refreshBookings($appointment);
    }

    public function tokenMatches(StaffingInvitation $invitation, string $token): bool
    {
        return is_string($invitation->response_token_hash)
            && hash_equals($invitation->response_token_hash, hash('sha256', $token, true));
    }

    public function withdraw(StaffingInvitation $invitation): void
    {
        $appointment = DB::transaction(function () use ($invitation): Appointment {
            [$appointment, $request] = $this->lockRequest($invitation->request);
            $locked = $request->invitations()->whereKey($invitation->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['waiting', 'pending'], true)) {
                throw new RuntimeException('Only an unanswered invitation can be withdrawn.');
            }
            $this->finish($locked, 'withdrawn');
            $this->release($locked, $appointment);
            $this->updateState($request);
            $this->queue($request);

            return $appointment;
        }, 3);
        $this->calendars->safeSyncAppointment($appointment);
    }

    public function setPaused(StaffingRequest $request, bool $paused): void
    {
        DB::transaction(function () use ($request, $paused): void {
            [$appointment, $locked] = $this->lockRequest($request);
            $this->assertActiveAppointment($appointment);
            if ($locked->closed_at_utc !== null || ! $this->sameTime($locked, $appointment)) {
                throw new RuntimeException('This staffing request is closed or its time has changed.');
            }
            $locked->update(['automatic_paused' => $paused]);
            if (! $paused && $locked->activated_at_utc !== null) {
                $this->queue($locked);
            }
        }, 3);
    }

    /** Restored new staffing allocations must also respect the person's resource aliases. */
    public function assertCanRestore(Appointment $appointment): void
    {
        foreach (StaffingInvitation::query()->whereHas('request', fn ($query) => $query->where('appointment_id', $appointment->getKey()))
            ->where('status', 'accepted')->with('resource')->orderBy('resource_id')->get() as $invitation) {
            try {
                $resource = $this->availability->lockResource($invitation->resource);
                if ($resource->person_id !== $invitation->person_id) {
                    throw new StaffingUnavailableException('A previously accepted staffing resource now belongs to another person.');
                }
                $this->availability->assertAvailable($resource, $appointment);
            } catch (StaffingUnavailableException $exception) {
                throw new \App\Exceptions\BookingRestorationException($exception->getMessage(), previous: $exception);
            }
        }
    }

    /** Idempotent worker/scheduler entry point; one pending offer per vacancy. */
    public function process(StaffingRequest $request): void
    {
        $changedAppointment = DB::transaction(function () use ($request): ?Appointment {
            [$appointment, $locked] = $this->lockRequest($request);
            if ($locked->closed_at_utc !== null || $locked->activated_at_utc === null) {
                return null;
            }
            $hasBooking = $this->hasLiveBooking($appointment);
            $hasHold = $appointment->bookingHolds()->where('status', 'active')->where('expires_at_utc', '>', now('UTC'))->exists();
            if ($appointment->status !== AppointmentStatus::Scheduled || ! $this->sameTime($locked, $appointment)
                || $appointment->starts_at_utc->lte(now('UTC')) || (! $hasBooking && ! $hasHold)) {
                $this->close($locked, $appointment);

                return $appointment;
            }
            $changed = false;
            foreach ($locked->invitations()->where('status', 'pending')->where('expires_at_utc', '<=', now('UTC'))->get() as $invitation) {
                $this->finish($invitation, 'expired');
                $changed = $this->release($invitation, $appointment) || $changed;
            }
            $this->updateState($locked);
            if ($hasBooking && $locked->escalation_mode === 'automatic' && ! $locked->automatic_paused
                && config('staffing.automatic_enabled', true) && $locked->group->is_active
                && now('UTC')->lt($locked->starts_at_utc->subMinutes($locked->cutoff_minutes))) {
                $slots = max(0, $locked->vacancies() - $locked->pendingCount());
                $attempts = $locked->invitations()->where('origin', 'on_demand')->count();
                foreach ($locked->group->members()->wherePivot('automatic_eligible', true)
                    ->orderByPivot('priority')->orderBy('resources.id')->get() as $candidate) {
                    if ($slots === 0 || $attempts >= $locked->max_invitations) {
                        break;
                    }
                    try {
                        $this->assertCanInvite($locked, $candidate, $appointment);
                    } catch (StaffingUnavailableException) {
                        continue;
                    }
                    $invitation = $this->newInvitation($locked, $candidate);
                    $this->send($invitation, true);
                    $slots--;
                    $attempts++;
                }
                $this->updateState($locked);
            }

            return $changed ? $appointment : null;
        }, 3);
        if ($changedAppointment !== null) {
            $this->calendars->safeSyncAppointment($changedAppointment);
        }
    }

    public function processPending(): int
    {
        $count = 0;
        StaffingRequest::query()->whereNull('closed_at_utc')->whereNotNull('activated_at_utc')
            ->where('status', '!=', 'filled')->orderBy('id')->chunkById(100, function ($requests) use (&$count): void {
                foreach ($requests as $request) {
                    try {
                        $this->process($request);
                        $count++;
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $count;
    }

    public function closeForAppointment(Appointment $appointment): void
    {
        DB::transaction(function () use ($appointment): void {
            $locked = Appointment::query()->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();
            foreach ($locked->staffingRequests()->whereNull('closed_at_utc')->lockForUpdate()->get() as $request) {
                $this->close($request, $locked);
            }
        }, 3);
    }

    private function createRequest(Appointment $appointment, ResourceGroup $group, int $minimum, int $desired, array $overrides = []): StaffingRequest
    {
        return $appointment->staffingRequests()->create(array_replace([
            'organization_id' => $appointment->organization_id,
            'resource_group_id' => $group->getKey(), 'group_name' => $group->name,
            'minimum_staff' => $minimum, 'desired_staff' => $desired,
            'escalation_mode' => $group->escalation_mode,
            'response_timeout_minutes' => $group->response_timeout_minutes,
            'cutoff_minutes' => $group->cutoff_minutes, 'max_invitations' => $group->max_invitations,
            'starts_at_utc' => $appointment->starts_at_utc, 'ends_at_utc' => $appointment->ends_at_utc,
            'status' => 'waiting',
        ], $overrides));
    }

    private function snapshotConfiguredCandidates(StaffingRequest $request, array $ids): void
    {
        foreach ($request->appointment->resources()->whereIn('resources.id', $ids)->with('person')->get() as $resource) {
            // A conditional answer can promote an optional resource to a separate
            // required duty. Never take ownership of (and later release) that duty.
            if (($resource->pivot->is_required && (blank($request->legacy_replacement_group)
                    || Str::lower(Str::squish((string) $resource->pivot->replacement_group)) !== Str::lower(Str::squish($request->legacy_replacement_group))))
                || ! $request->group->members()->whereKey($resource->getKey())->exists()
                || $resource->person_id === null) {
                continue;
            }
            $request->invitations()->create([
                'resource_id' => $resource->getKey(), 'person_id' => $resource->person_id,
                'origin' => 'configured', 'owns_allocation' => true, 'status' => 'waiting',
            ]);
        }
    }

    private function assertCanInvite(StaffingRequest $request, Resource $resource, Appointment $appointment): void
    {
        $this->assertMember($request, $resource);
        if ($request->vacancies() < 1) {
            throw new StaffingUnavailableException('This group already has its desired staffing.');
        }
        if ($request->invitations()->where(fn ($query) => $query->where('resource_id', $resource->getKey())
            ->orWhere('person_id', $resource->person_id))->exists()
            || ResourceConfirmation::query()->where('appointment_id', $appointment->getKey())->where('person_id', $resource->person_id)
                ->where('status', 'declined')->exists()
            || StaffingInvitation::query()->whereHas('request', fn ($query) => $query->where('appointment_id', $appointment->getKey()))
                ->where('person_id', $resource->person_id)->where('status', 'declined')->exists()) {
            throw new StaffingUnavailableException('This person has already been asked or declined this appointment. Choose another group member.');
        }
        $this->assertPersonNotAssigned($request, $resource, $appointment);
        $this->availability->assertAvailable($resource, $appointment);
    }

    private function assertMember(StaffingRequest $request, Resource $resource): void
    {
        $group = $request->group()->sharedLock()->firstOrFail();
        if (! $group->is_active || $group->members()->whereKey($resource->getKey())->sharedLock()->first() === null) {
            throw new StaffingUnavailableException('This resource is no longer a member of the active group.');
        }
    }

    private function assertPersonNotAssigned(StaffingRequest $request, Resource $resource, Appointment $appointment, ?StaffingInvitation $self = null): void
    {
        if (StaffingInvitation::query()->whereHas('request', fn ($query) => $query->where('appointment_id', $appointment->getKey()))
            ->where('person_id', $resource->person_id)->where('status', 'accepted')->exists()) {
            throw new StaffingUnavailableException('This person already fills a staffing position for this appointment.');
        }
        $assigned = $appointment->resources()->where('person_id', $resource->person_id);
        if ($self?->owns_allocation) {
            $assigned->where('resources.id', '!=', $self->resource_id);
        }
        if ($assigned->exists()) {
            throw new StaffingUnavailableException('This person is already assigned to another duty for this appointment.');
        }
    }

    private function newInvitation(StaffingRequest $request, Resource $resource, ?Person $actor = null): StaffingInvitation
    {
        return $request->invitations()->create([
            'resource_id' => $resource->getKey(), 'person_id' => $resource->person_id,
            'invited_by_person_id' => $actor?->getKey(), 'origin' => 'on_demand', 'status' => 'waiting',
        ]);
    }

    private function send(StaffingInvitation $invitation, bool $automatic): void
    {
        $request = $invitation->request;
        $deadline = $automatic ? $request->starts_at_utc->subMinutes($request->cutoff_minutes) : $request->starts_at_utc;
        $expiry = now('UTC')->addMinutes($request->response_timeout_minutes)->min($deadline);
        if ($expiry->lte(now('UTC'))) {
            throw new StaffingUnavailableException('There is no response time remaining for this invitation.');
        }
        $token = Str::random(64);
        $invitation->update([
            'status' => 'pending', 'response_token_hash' => hash('sha256', $token, true),
            'expires_at_utc' => $expiry, 'notification_sent_at_utc' => now('UTC'),
        ]);
        Notification::route('mail', $invitation->person->primary_email)->notify(new StaffingInvitationEmail($invitation, $token));
    }

    private function finish(StaffingInvitation $invitation, string $status, ?string $note = null): void
    {
        $invitation->fill(['status' => $status, 'response_note' => $note ?: null,
            'responded_at_utc' => now('UTC'), 'response_token_hash' => null])->save();
    }

    private function release(StaffingInvitation $invitation, Appointment $appointment): bool
    {
        if (! $invitation->owns_allocation) {
            return false;
        }
        $otherDuty = ResourceConfirmation::query()->where('appointment_id', $appointment->getKey())
            ->where('resource_id', $invitation->resource_id)->whereIn('status', ['pending', 'accepted'])->exists();
        $otherStaffing = StaffingInvitation::query()->where('id', '!=', $invitation->getKey())
            ->whereHas('request', fn ($query) => $query->where('appointment_id', $appointment->getKey()))
            ->where('resource_id', $invitation->resource_id)->whereIn('status', ['waiting', 'pending', 'accepted'])->exists();
        if ($otherDuty || $otherStaffing) {
            return false;
        }
        $appointment->resources()->detach($invitation->resource_id);
        $invitation->update(['owns_allocation' => false]);

        return true;
    }

    private function close(StaffingRequest $request, Appointment $appointment): void
    {
        foreach ($request->invitations()->whereIn('status', ['waiting', 'pending'])->get() as $invitation) {
            $this->finish($invitation, 'withdrawn');
            $this->release($invitation, $appointment);
        }
        $request->update(['status' => 'closed', 'closed_at_utc' => now('UTC')]);
    }

    private function updateState(StaffingRequest $request): void
    {
        $request->update(['status' => $request->closed_at_utc !== null ? 'closed'
            : ($request->activated_at_utc === null ? 'waiting'
                : ($request->vacancies() === 0 ? 'filled' : ($request->pendingCount() > 0 ? 'awaiting' : 'action_required')))]);
    }

    private function lockRequest(StaffingRequest $request): array
    {
        $appointment = Appointment::query()->whereKey($request->appointment_id)->lockForUpdate()->firstOrFail();
        $locked = StaffingRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

        return [$appointment, $locked];
    }

    private function assertOpen(StaffingRequest $request, Appointment $appointment): void
    {
        $this->assertActiveAppointment($appointment);
        if ($request->closed_at_utc !== null || $request->activated_at_utc === null || ! $this->sameTime($request, $appointment)) {
            throw new RuntimeException('This staffing request is closed, awaiting booking prerequisites, or its time has changed.');
        }
    }

    private function assertActiveAppointment(Appointment $appointment): void
    {
        if ($appointment->status !== AppointmentStatus::Scheduled || $appointment->starts_at_utc->lte(now('UTC'))
            || ! $this->hasLiveBooking($appointment)) {
            throw new RuntimeException('This appointment is no longer active or has already started.');
        }
    }

    private function hasLiveBooking(Appointment $appointment): bool
    {
        return $appointment->bookings()->whereNotIn('status', ['cancelled', 'declined'])->exists();
    }

    private function sameTime(StaffingRequest $request, Appointment $appointment): bool
    {
        return $request->starts_at_utc->equalTo($appointment->starts_at_utc) && $request->ends_at_utc->equalTo($appointment->ends_at_utc);
    }

    private function queue(StaffingRequest $request): void
    {
        $uuid = $request->uuid;
        $dispatch = function () use ($uuid): void {
            try {
                ProcessStaffingRequest::dispatch($uuid)->afterCommit();
            } catch (\Throwable $exception) {
                // The SQL request is durable; the minute scheduler can recover it.
                // A queue outage must not turn a committed acceptance into an error.
                report($exception);
            }
        };
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($dispatch);
        } else {
            $dispatch();
        }
    }

    private function refreshBookings(Appointment $appointment): void
    {
        foreach ($appointment->bookings()->whereNotIn('status', ['cancelled', 'declined'])->get() as $booking) {
            app(BookingWorkflowService::class)->refreshStatus($booking);
        }
    }
}
