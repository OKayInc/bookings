<?php

namespace Tests\Feature;

use App\Domain\Availability\AvailabilityScheduleService;
use App\Domain\Bookings\BookingCancellationService;
use App\Domain\Bookings\BookingCreationService;
use App\Domain\Bookings\BookingRescheduleService;
use App\Domain\Bookings\BookingRestorationService;
use App\Domain\Bookings\BookingWorkflowService;
use App\Domain\Bookings\PublicBookingHoldService;
use App\Domain\Bookings\ResourceConfirmationService;
use App\Domain\Staffing\StaffingService;
use App\Enums\AvailabilityScope;
use App\Enums\ResourceConfirmationStatus;
use App\Jobs\ProcessStaffingRequest;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\AppointmentTypeStaffingGroup;
use App\Models\Booking;
use App\Models\BookingHold;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Resource;
use App\Models\ResourceConfirmation;
use App\Models\ResourceGroup;
use App\Models\StaffingInvitation;
use App\Models\StaffingRequest;
use App\Models\User;
use App\Notifications\BookingStatusChangedEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class OnDemandStaffingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-21 10:00:00 UTC');
        Notification::fake();
        Queue::fake([ProcessStaffingRequest::class]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_owner_can_invite_help3_after_two_optional_helpers_decline_without_changing_the_type(): void
    {
        $c = $this->context();
        $this->assertSame(2, $c['request']->invitations()->where('status', 'pending')->count());
        $this->assertSame(0, ResourceConfirmation::count(), 'Managed candidates must not receive duplicate legacy confirmations.');
        $this->declineConfigured($c);

        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
        $this->assertSame('action_required', $c['request']->fresh()->status);
        $this->assertSame(0, $c['appointment']->resources()->count(), 'Declining optional helpers release their allocation.');
        $this->assertSame(2, $c['request']->invitations()->count(), 'Manual mode must not invite the standby helper automatically.');

        $invite = $this->service()->invite($c['request'], $c['resources'][2]);
        $this->assertSame('pending', $invite->status);
        $this->assertSame('on_demand', $invite->origin);
        $this->assertFalse($c['appointment']->resources()->whereKey($c['resources'][2]->getKey())->exists());
        $this->assertFalse($c['type']->resources()->whereKey($c['resources'][2]->getKey())->exists());

        $this->service()->respond($invite, 'accepted', 'I can help.');
        $this->assertSame('accepted', $invite->fresh()->status);
        $this->assertSame('filled', $c['request']->fresh()->status);
        $this->assertSame([$c['resources'][2]->getKey()], $c['appointment']->resources()->pluck('resources.id')->all());
        $this->assertSame(2, $c['type']->resources()->count());
        $this->assertSame(3, $c['group']->members()->count());
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
    }

    public function test_minimum_blocks_confirmation_but_desired_shortfall_does_not_after_minimum_is_met(): void
    {
        $c = $this->context(minimum: 1, desired: 2);
        $this->assertSame('pending_staff_confirmation', $c['booking']->fresh()->status->value);
        $this->service()->respond($this->invitationFor($c, 0), 'declined');
        $this->service()->respond($this->invitationFor($c, 1), 'declined');
        $this->assertSame('pending_staff_confirmation', $c['booking']->fresh()->status->value);
        $this->assertSame('scheduled', $c['appointment']->fresh()->status->value);

        $third = $this->service()->invite($c['request'], $c['resources'][2]);
        $this->service()->respond($third, 'accepted');
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
        $this->assertSame(1, $c['request']->filledCount());
        $this->assertSame(1, $c['request']->vacancies());
        $this->assertSame('action_required', $c['request']->fresh()->status);
    }

    public function test_required_group_acceptance_notifies_client_even_when_initial_payment_is_due(): void
    {
        $c = $this->context(minimum: 1, desired: 2);
        $c['booking']->update(['price_minor' => 5000, 'initial_payment_due_minor' => 2000]);
        Notification::fake();
        $this->service()->respond($this->invitationFor($c, 0), 'accepted');
        $this->assertSame('pending_payment', $c['booking']->fresh()->status->value);
        $this->assertSame(1, $c['request']->vacancies());
        Notification::assertSentOnDemand(BookingStatusChangedEmail::class,
            fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === $c['booking']->email
                && str_contains(implode(' ', $notification->toMail($notifiable)->introLines),
                    "Please don't forget the initial CAD 20.00 deposit/payment."));
        $this->service()->respond($this->invitationFor($c, 1), 'accepted');
        Notification::assertSentOnDemandTimes(BookingStatusChangedEmail::class, 1);
    }

    public function test_group_defaults_to_manual_and_membership_does_not_assign_an_appointment_type(): void
    {
        $organization = Organization::factory()->create();
        $group = ResourceGroup::create(['organization_id' => $organization->getKey(), 'name' => 'On call'])->fresh();
        $resource = $this->personResource($organization, 'Server');
        $group->members()->attach($resource->getKey());

        $this->assertSame('manual', $group->escalation_mode);
        $this->assertSame(0, $resource->appointmentTypes()->count());
        $this->assertSame(0, $resource->appointments()->count());
    }

    public function test_enabling_a_type_rule_does_not_convert_an_existing_live_appointment(): void
    {
        $c = $this->context(snapshot: false, activate: false);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);

        $this->assertSame(0, StaffingRequest::count());
        $this->assertNull($c['appointment']->fresh()->staffing_snapshotted_at_utc);
        $this->assertSame(2, ResourceConfirmation::count());
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
        $this->assertSame(2, $c['appointment']->resources()->count());
    }

    public function test_owner_can_explicitly_add_an_on_demand_request_to_a_live_legacy_appointment(): void
    {
        $c = $this->context(snapshot: false, activate: false);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        foreach (ResourceConfirmation::all() as $confirmation) {
            app(ResourceConfirmationService::class)->respond($confirmation, ResourceConfirmationStatus::Declined, null);
        }
        app(BookingWorkflowService::class)->refreshStatus($c['booking']->fresh());
        $history = ResourceConfirmation::orderBy('id')->pluck('status', 'id')->all();
        $request = $this->service()->openForAppointment($c['appointment'], $c['group'], 0, 1);
        $this->assertRejected(fn () => $this->service()->invite($request, $c['resources'][0]));
        $third = $this->service()->invite($request, $c['resources'][2]);
        $this->service()->respond($third, 'accepted');

        $this->assertSame($history, ResourceConfirmation::orderBy('id')->pluck('status', 'id')->all());
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
        $this->assertTrue($c['appointment']->resources()->whereKey($c['resources'][2]->getKey())->exists());
        $this->assertFalse($c['type']->resources()->whereKey($c['resources'][2]->getKey())->exists());
    }

    public function test_new_group_confirmation_works_even_when_legacy_staff_confirmation_is_disabled(): void
    {
        $c = $this->context(minimum: 1, activate: false);
        $c['booking']->update(['requires_resource_confirmation' => false]);
        $c['type']->update(['requires_resource_confirmation' => false]);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $this->assertSame('pending_staff_confirmation', $c['booking']->fresh()->status->value);
        $this->assertSame(2, $c['request']->pendingCount());
        $this->service()->respond($this->invitationFor($c, 0), 'accepted');
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
        $this->assertSame(0, ResourceConfirmation::count());
    }

    public function test_new_requests_wait_for_booking_prerequisites_before_sending_invitations(): void
    {
        $c = $this->context(minimum: 1, activate: false);
        $c['type']->update(['email_verification_mode' => 'before_confirmation']);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $this->assertSame('pending_email_verification', $c['booking']->fresh()->status->value);
        $this->assertSame(0, $c['request']->pendingCount());
        $this->assertNull($c['request']->fresh()->activated_at_utc);

        $c['booking']->update(['email_verified_at' => now('UTC')]);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']->fresh());
        $this->assertSame(2, $c['request']->pendingCount());
        $this->assertSame('pending_staff_confirmation', $c['booking']->fresh()->status->value);
    }

    public function test_live_request_keeps_staffing_settings_when_type_and_group_are_edited(): void
    {
        $c = $this->context();
        $c['rule']->update(['minimum_staff' => 2, 'desired_staff' => 3]);
        $c['group']->update(['name' => 'Renamed helpers', 'escalation_mode' => 'automatic', 'response_timeout_minutes' => 5]);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']->fresh());
        $request = $c['request']->fresh();

        $this->assertSame(0, $request->minimum_staff);
        $this->assertSame(1, $request->desired_staff);
        $this->assertSame('Help', $request->group_name);
        $this->assertSame('manual', $request->escalation_mode);
        $this->assertSame(120, $request->response_timeout_minutes);
    }

    public function test_unmanaged_required_staff_keep_the_original_decline_behavior(): void
    {
        $c = $this->context(activate: false);
        $required = $this->personResource($c['organization'], 'Lead photographer');
        $c['appointment']->resources()->attach($required->getKey(), ['is_required' => true]);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']->fresh());
        $confirmation = ResourceConfirmation::where('resource_id', $required->getKey())->firstOrFail();
        app(ResourceConfirmationService::class)->respond($confirmation, ResourceConfirmationStatus::Declined, null);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']->fresh());

        $this->assertSame('declined', $c['booking']->fresh()->status->value);
    }

    public function test_conditional_required_duty_is_not_released_as_an_optional_staffing_candidate(): void
    {
        $c = $this->context(snapshot: false, activate: false);
        $c['appointment']->resources()->updateExistingPivot($c['resources'][0]->getKey(), ['is_required' => true]);
        $this->service()->snapshot($c['appointment']);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $request = StaffingRequest::where('appointment_id', $c['appointment']->getKey())->firstOrFail();
        $this->assertSame(1, $request->invitations()->count());
        $this->service()->respond($request->invitations()->firstOrFail(), 'declined');

        $retained = $c['appointment']->resources()->firstOrFail();
        $this->assertSame($c['resources'][0]->getKey(), $retained->getKey());
        $this->assertTrue((bool) $retained->pivot->is_required);
        $this->assertSame('pending', ResourceConfirmation::where('resource_id', $retained->getKey())->firstOrFail()->status->value);
        $this->assertSame('pending_staff_confirmation', $c['booking']->fresh()->status->value);
    }

    public function test_automatic_mode_moves_sequentially_and_stops_at_attempt_cap(): void
    {
        $c = $this->context(mode: 'automatic', initial: 0, activate: false);
        $c['request']->update(['max_invitations' => 2]);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $this->service()->process($c['request']);
        $first = $this->invitationFor($c, 0);
        $this->assertSame('pending', $first->status);
        $this->assertSame(1, $c['request']->invitations()->count());
        $this->service()->process($c['request']);
        $this->assertSame(1, $c['request']->invitations()->count());

        $this->service()->respond($first, 'declined');
        $this->service()->process($c['request']);
        $second = $this->invitationFor($c, 1);
        $this->assertSame('pending', $second->status);
        $second->update(['expires_at_utc' => now('UTC')->subSecond()]);
        $this->service()->process($c['request']);

        $this->assertSame('expired', $second->fresh()->status);
        $this->assertSame(2, $c['request']->invitations()->count());
        $this->assertSame(0, $c['request']->pendingCount());
        $this->assertSame('action_required', $c['request']->fresh()->status);
        $this->assertSame(0, $c['appointment']->resources()->count());
    }

    public function test_queued_escalation_job_survives_serialization_and_is_idempotent(): void
    {
        $c = $this->context(mode: 'automatic', initial: 0, activate: false);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $queued = null;
        Queue::assertPushed(ProcessStaffingRequest::class, function ($job) use (&$queued): bool {
            $queued = $job;
            return true;
        });
        $this->assertNotNull($queued);
        $serialized = serialize($queued);
        $this->assertJson(json_encode(['command' => $serialized], JSON_THROW_ON_ERROR));
        $restored = unserialize($serialized);
        $restored->handle($this->service());
        $restored->handle($this->service());
        $this->assertSame(1, $c['request']->pendingCount());
        $this->assertSame(1, $c['request']->invitations()->count());
    }

    public function test_automatic_mode_skips_ineligible_or_inactive_members(): void
    {
        $c = $this->context(mode: 'automatic', initial: 0, activate: false);
        $c['group']->members()->updateExistingPivot($c['resources'][0]->getKey(), ['automatic_eligible' => false]);
        $c['resources'][1]->update(['is_active' => false]);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $this->service()->process($c['request']);

        $this->assertSame(1, $c['request']->invitations()->count());
        $this->assertSame($c['resources'][2]->getKey(), $c['request']->invitations()->firstOrFail()->resource_id);
    }

    public function test_pause_prevents_automatic_invitations_until_resumed(): void
    {
        $c = $this->context(mode: 'automatic', initial: 0, activate: false);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $this->service()->setPaused($c['request'], true);
        $this->service()->process($c['request']);
        $this->assertSame(0, $c['request']->invitations()->count());

        $this->service()->setPaused($c['request'], false);
        $this->service()->process($c['request']);
        $this->assertSame(1, $c['request']->pendingCount());
    }

    public function test_cutoff_stops_automatic_escalation_without_cancelling_the_booking(): void
    {
        $c = $this->context(mode: 'automatic', minimum: 1, initial: 0, activate: false);
        CarbonImmutable::setTestNow($c['appointment']->starts_at_utc->subMinutes(30));
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $this->service()->process($c['request']);

        $this->assertSame(0, $c['request']->invitations()->count());
        $this->assertSame('action_required', $c['request']->fresh()->status);
        $this->assertSame('pending_staff_confirmation', $c['booking']->fresh()->status->value);
        $this->assertSame('scheduled', $c['appointment']->fresh()->status->value);
    }

    public function test_a_declined_person_is_not_invited_twice_for_the_same_request(): void
    {
        $c = $this->context();
        $this->declineConfigured($c);
        $this->assertRejected(fn () => $this->service()->invite($c['request'], $c['resources'][0]));
        $this->assertSame(2, $c['request']->invitations()->count());
    }

    public function test_availability_is_rechecked_when_an_unreserved_invitation_is_accepted(): void
    {
        $c = $this->context(initial: 0);
        $invite = $this->service()->invite($c['request'], $c['resources'][2]);
        $other = $c['appointment']->replicate();
        $other->save();
        $other->resources()->attach($c['resources'][2]->getKey(), ['is_required' => true]);

        $this->assertRejected(fn () => $this->service()->respond($invite, 'accepted'));
        $this->assertNotSame('accepted', $invite->fresh()->status);
        $this->assertFalse($c['appointment']->resources()->whereKey($c['resources'][2]->getKey())->exists());
        $this->assertTrue($other->resources()->whereKey($c['resources'][2]->getKey())->exists());
    }

    public function test_removed_membership_or_revoked_resource_sharing_prevents_acceptance(): void
    {
        $c = $this->context(initial: 0);
        $invite = $this->service()->invite($c['request'], $c['resources'][2]);
        $c['group']->members()->detach($c['resources'][2]->getKey());
        $this->assertRejected(fn () => $this->service()->respond($invite, 'accepted'));
        $this->assertSame(0, $c['appointment']->resources()->count());

        $other = $this->service()->invite($c['request'], $c['resources'][1]);
        $c['resources'][1]->organizations()->detach($c['organization']->getKey());
        $this->assertRejected(fn () => $this->service()->respond($other, 'accepted'));
        $this->assertSame(0, $c['appointment']->resources()->count());
    }

    public function test_first_acceptance_fills_last_position_and_supersedes_other_pending_invites(): void
    {
        $c = $this->context(initial: 0);
        $first = $this->service()->invite($c['request'], $c['resources'][0]);
        $second = $this->service()->invite($c['request'], $c['resources'][1]);
        $this->service()->respond($first, 'accepted');
        $this->assertSame('superseded', $second->fresh()->status);
        $this->assertRejected(fn () => $this->service()->respond($second, 'accepted'));
        $this->assertSame(1, $c['request']->filledCount());
        $this->assertSame([$c['resources'][0]->getKey()], $c['appointment']->resources()->pluck('resources.id')->all());
    }

    public function test_invalid_expired_or_replayed_response_tokens_do_not_allocate_staff(): void
    {
        $c = $this->context(initial: 0);
        $invite = $this->service()->invite($c['request'], $c['resources'][2]);
        $invite->update(['response_token_hash' => hash('sha256', 'known-private-token', true)]);
        $this->assertRejected(fn () => $this->service()->respond($invite, 'accepted', token: 'wrong-token'));
        $this->assertSame(0, $c['appointment']->resources()->count());
        $this->service()->respond($invite, 'accepted', token: 'known-private-token');
        $this->assertRejected(fn () => $this->service()->respond($invite, 'accepted', token: 'known-private-token'));
        $this->assertSame(1, $c['appointment']->resources()->count());
    }

    public function test_expiry_is_checked_even_before_the_scheduler_runs(): void
    {
        $c = $this->context(initial: 0);
        $invite = $this->service()->invite($c['request'], $c['resources'][2]);
        $invite->update(['expires_at_utc' => now('UTC')->subSecond()]);
        $this->assertRejected(fn () => $this->service()->respond($invite, 'accepted'));
        $this->assertNotSame('accepted', $invite->fresh()->status);
        $this->assertSame(0, $c['appointment']->resources()->count());
    }

    public function test_group_session_has_one_staffing_request_and_partial_cancellation_keeps_it_active(): void
    {
        $c = $this->context(initial: 0);
        $second = $c['booking']->replicate();
        $second->reference = 'ONDEMAND0002';
        $second->save();
        app(BookingWorkflowService::class)->refreshStatus($second);
        $invite = $this->service()->invite($c['request'], $c['resources'][2]);
        app(BookingCancellationService::class)->cancelByStaff($c['booking']);

        $this->assertSame(1, StaffingRequest::count());
        $this->assertSame('pending', $invite->fresh()->status);
        $this->assertSame('scheduled', $c['appointment']->fresh()->status->value);
        $this->service()->respond($invite, 'accepted');
        $this->assertSame('confirmed', $second->fresh()->status->value);
    }

    public function test_a_live_capacity_hold_preserves_staffing_after_the_last_booking_cancels(): void
    {
        $c = $this->context(mode: 'automatic', initial: 0);
        $hold = BookingHold::create([
            'organization_id' => $c['organization']->getKey(), 'appointment_type_id' => $c['type']->getKey(),
            'appointment_id' => $c['appointment']->getKey(), 'token_hash' => random_bytes(32),
            'starts_at_utc' => $c['appointment']->starts_at_utc, 'ends_at_utc' => $c['appointment']->ends_at_utc,
            'blocked_starts_at_utc' => $c['appointment']->blocked_starts_at_utc, 'blocked_ends_at_utc' => $c['appointment']->blocked_ends_at_utc,
            'booking_timezone' => 'UTC', 'duration_value' => 60, 'attendee_count' => 1,
            'status' => 'active', 'expires_at_utc' => now('UTC')->addMinutes(15),
        ]);
        app(BookingCancellationService::class)->cancelByStaff($c['booking']);
        $this->service()->process($c['request']);
        $this->assertNull($c['request']->fresh()->closed_at_utc);
        $this->assertSame('scheduled', $c['appointment']->fresh()->status->value);
        $this->assertSame(0, $c['request']->invitations()->count(), 'Do not send new automatic offers while only a customer hold remains.');

        $joining = $c['booking']->replicate();
        $joining->reference = 'HOLDJOIN0001';
        $joining->status = 'confirmed';
        $joining->save();
        $hold->update(['status' => 'consumed']);
        app(BookingWorkflowService::class)->refreshStatus($joining);
        $this->service()->process($c['request']);
        $this->assertSame(1, $c['request']->pendingCount());
        $this->assertSame(1, StaffingRequest::count());
    }

    public function test_durable_requests_can_be_recovered_by_the_scheduler_when_queue_dispatch_fails(): void
    {
        $c = $this->context(mode: 'automatic', initial: 0, activate: false);
        Bus::partialMock()->shouldReceive('dispatch')->once()
            ->with(\Mockery::type(ProcessStaffingRequest::class))
            ->andThrow(new RuntimeException('Simulated queue outage'));
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $this->assertNotNull($c['request']->fresh()->activated_at_utc);
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
        $this->assertSame(0, $c['request']->invitations()->count());

        $this->service()->processPending();
        $this->assertSame(1, $c['request']->pendingCount());
    }

    public function test_cancelling_the_last_booking_closes_pending_invitations(): void
    {
        $c = $this->context(initial: 0);
        $invite = $this->service()->invite($c['request'], $c['resources'][2]);
        app(BookingCancellationService::class)->cancelByStaff($c['booking']);

        $this->assertSame('closed', $c['request']->fresh()->status);
        $this->assertNotSame('pending', $invite->fresh()->status);
        $this->assertRejected(fn () => $this->service()->respond($invite, 'accepted'));
        $this->assertSame(0, $c['appointment']->resources()->count());
    }

    public function test_opted_in_legacy_replacement_pool_exhaustion_awaits_owner_instead_of_declining(): void
    {
        $c = $this->context(minimum: 1, snapshot: false, activate: false);
        $c['rule']->update(['legacy_replacement_group' => 'Help']);
        foreach (array_slice($c['resources'], 0, 2) as $resource) {
            $c['type']->resources()->updateExistingPivot($resource->getKey(), ['is_required' => true, 'requirement_mode' => 'replacement', 'replacement_group' => 'Help']);
            $c['appointment']->resources()->updateExistingPivot($resource->getKey(), ['is_required' => true, 'replacement_group' => 'Help']);
        }
        $this->service()->snapshot($c['appointment']);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $c['request'] = StaffingRequest::where('appointment_id', $c['appointment']->getKey())->firstOrFail();
        $this->assertSame(0, ResourceConfirmation::count());
        $this->declineConfigured($c);
        $this->assertSame('pending_staff_confirmation', $c['booking']->fresh()->status->value);
        $this->assertSame('scheduled', $c['appointment']->fresh()->status->value);
        $third = $this->service()->invite($c['request'], $c['resources'][2]);
        $this->service()->respond($third, 'accepted');
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
        $this->assertSame('Help', $c['appointment']->resources()->firstOrFail()->pivot->replacement_group);
    }

    public function test_a_joining_booking_uses_the_sessions_accepted_staff_without_a_second_confirmation(): void
    {
        $c = $this->context(minimum: 1, desired: 2);
        $c['type']->update(['attendance_mode' => 'group', 'capacity' => 4]);
        $c['appointment']->update(['capacity' => 4]);
        $first = $this->invitationFor($c, 0);
        $this->service()->respond($first, 'accepted');
        $second = $c['booking']->replicate();
        $second->reference = 'ONDEMAND0002';
        $second->save();
        app(BookingWorkflowService::class)->refreshStatus($second);

        $this->assertSame('confirmed', $second->fresh()->status->value);
        $this->assertSame('accepted', $first->fresh()->status);
        $this->assertSame(1, StaffingRequest::count());
        $this->assertSame(2, StaffingInvitation::count());
        $this->assertSame(0, ResourceConfirmation::count());
    }

    public function test_restoration_reopens_demand_without_reactivating_old_private_links(): void
    {
        $c = $this->context(minimum: 1, initial: 0);
        $old = $this->service()->invite($c['request'], $c['resources'][2]);
        $old->update(['response_token_hash' => hash('sha256', 'pre-cancellation-link', true)]);
        app(BookingCancellationService::class)->cancelByStaff($c['booking']);
        app(BookingRestorationService::class)->restore($c['booking']->fresh(), $c['resources'][0]->person);

        $this->assertNull($c['request']->fresh()->closed_at_utc);
        $this->assertSame('pending_staff_confirmation', $c['booking']->fresh()->status->value);
        $this->assertSame('withdrawn', $old->fresh()->status);
        $this->assertFalse($this->service()->tokenMatches($old->fresh(), 'pre-cancellation-link'));
        $this->assertRejected(fn () => $this->service()->respond($old, 'accepted', token: 'pre-cancellation-link'));
        $new = $this->service()->invite($c['request'], $c['resources'][0]);
        $this->service()->respond($new, 'accepted');
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
    }

    public function test_restoring_accepted_staff_rechecks_overlapping_allocations_of_the_same_person(): void
    {
        $c = $this->context(minimum: 1, initial: 0);
        $invite = $this->service()->invite($c['request'], $c['resources'][0]);
        $this->service()->respond($invite, 'accepted');
        app(BookingCancellationService::class)->cancelByStaff($c['booking']);
        $alias = Resource::create([
            'organization_id' => $c['organization']->getKey(), 'person_id' => $c['resources'][0]->person_id,
            'type' => 'person', 'name' => 'Photographer at another job', 'timezone' => 'UTC', 'is_active' => true,
        ]);
        $otherType = $c['type']->replicate();
        $otherType->slug = 'different-service';
        $otherType->name = 'Different service';
        $otherType->save();
        $other = $c['appointment']->replicate();
        $other->appointment_type_id = $otherType->getKey();
        $other->status = 'scheduled';
        $other->save();
        $other->resources()->attach($alias->getKey(), ['is_required' => true]);

        $this->assertRejected(fn () => app(BookingRestorationService::class)->restore($c['booking']->fresh(), $c['resources'][1]->person));
        $this->assertSame('cancelled', $c['booking']->fresh()->status->value);
        $this->assertSame('cancelled', $c['appointment']->fresh()->status->value);
        $this->assertSame('closed', $c['request']->fresh()->status);
    }

    public function test_pausing_before_prerequisites_prevents_escalation_but_keeps_configured_confirmations(): void
    {
        $c = $this->context(mode: 'automatic', desired: 2, initial: 1, activate: false);
        $c['type']->update(['email_verification_mode' => 'before_confirmation']);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']);
        $this->service()->setPaused($c['request'], true);
        $c['booking']->update(['email_verified_at' => now('UTC')]);
        app(BookingWorkflowService::class)->refreshStatus($c['booking']->fresh());
        $this->service()->process($c['request']);

        $this->assertTrue($c['request']->fresh()->automatic_paused);
        $this->assertSame(1, $c['request']->invitations()->where('origin', 'configured')->where('status', 'pending')->count());
        $this->assertSame(0, $c['request']->invitations()->where('origin', 'on_demand')->count());
        $this->service()->respond($this->invitationFor($c, 0), 'declined');
        $this->service()->process($c['request']);
        $this->assertSame(0, $c['request']->invitations()->where('origin', 'on_demand')->count());
    }

    public function test_one_person_cannot_fill_two_positions_through_resource_aliases_or_another_group(): void
    {
        $c = $this->context(desired: 2, initial: 0);
        $alias = Resource::create([
            'organization_id' => $c['organization']->getKey(), 'person_id' => $c['resources'][0]->person_id,
            'name' => 'Same helper in another role', 'type' => 'person', 'timezone' => 'UTC', 'is_active' => true,
        ]);
        $c['group']->members()->attach($alias->getKey());
        $first = $this->service()->invite($c['request'], $c['resources'][0]);
        $this->assertRejected(fn () => $this->service()->invite($c['request'], $alias));
        $this->service()->respond($first, 'accepted');

        $group = ResourceGroup::create(['organization_id' => $c['organization']->getKey(), 'name' => 'Second role'])->fresh();
        $group->members()->attach($alias->getKey());
        $other = $this->service()->openForAppointment($c['appointment'], $group, 0, 1);
        $this->assertRejected(fn () => $this->service()->invite($other, $alias));
        $this->assertSame(1, $c['request']->filledCount());
        $this->assertSame(0, $other->filledCount());
        $this->assertSame(1, $c['appointment']->resources()->count());
    }

    public function test_declining_an_appointment_prevents_reinviting_the_person_through_another_group(): void
    {
        $c = $this->context(initial: 0);
        $first = $this->service()->invite($c['request'], $c['resources'][0]);
        $this->service()->respond($first, 'declined');
        $group = ResourceGroup::create(['organization_id' => $c['organization']->getKey(), 'name' => 'Backup role'])->fresh();
        $group->members()->attach($c['resources'][0]->getKey());
        $other = $this->service()->openForAppointment($c['appointment'], $group, 0, 1);

        $this->assertRejected(fn () => $this->service()->invite($other, $c['resources'][0]));
        $this->assertSame(0, $other->invitations()->count());
    }

    public function test_current_roster_allows_new_members_and_excludes_removed_members_without_editing_the_type(): void
    {
        $c = $this->context(initial: 0);
        $added = $this->personResource($c['organization'], 'New on-call helper');
        $c['group']->members()->attach($added->getKey());
        $c['group']->members()->detach($c['resources'][2]->getKey());
        $this->assertRejected(fn () => $this->service()->invite($c['request'], $c['resources'][2]));
        $invitation = $this->service()->invite($c['request'], $added);
        $this->assertSame('pending', $invitation->status);
        $this->assertSame(0, $c['type']->resources()->count());
        $this->assertSame(0, $c['appointment']->resources()->count());
    }

    public function test_rescheduling_into_an_existing_session_with_different_staffing_cannot_rewrite_either_session(): void
    {
        $c = $this->context(initial: 0);
        $c['type']->update(['attendance_mode' => 'group', 'capacity' => 4]);
        $c['appointment']->update(['capacity' => 4]);
        $c['rule']->update(['desired_staff' => 2]);
        $target = $c['appointment']->replicate();
        $target->staffing_snapshotted_at_utc = null;
        $target->starts_at_utc = $target->starts_at_utc->addDay();
        $target->ends_at_utc = $target->ends_at_utc->addDay();
        $target->blocked_starts_at_utc = $target->blocked_starts_at_utc->addDay();
        $target->blocked_ends_at_utc = $target->blocked_ends_at_utc->addDay();
        $target->save();
        $this->service()->snapshot($target);
        $joining = $c['booking']->replicate();
        $joining->reference = 'TARGET000001';
        $joining->appointment_id = $target->getKey();
        $joining->save();
        app(BookingWorkflowService::class)->refreshStatus($joining);
        $lease = app(PublicBookingHoldService::class)->acquire($c['type']->fresh(['organization', 'resources']), $target->starts_at_utc, 60, 'UTC', 1);

        $this->assertRejected(fn () => app(BookingRescheduleService::class)->applyFromHold($c['booking']->fresh(), $lease->token, false));
        $this->assertSame($c['appointment']->getKey(), $c['booking']->fresh()->appointment_id);
        $this->assertSame(1, $c['request']->fresh()->desired_staff);
        $this->assertSame(2, StaffingRequest::where('appointment_id', $target->getKey())->firstOrFail()->desired_staff);
        $this->assertSame(1, $target->bookings()->count());
    }

    public function test_actual_booking_creation_snapshots_new_staffing_and_does_not_modify_the_roster(): void
    {
        $c = $this->context(snapshot: false, activate: false);
        $start = $c['appointment']->starts_at_utc->addDay();
        $lease = app(PublicBookingHoldService::class)->acquire($c['type']->fresh(['organization', 'resources']), $start, 60, 'UTC', 1);
        $created = app(BookingCreationService::class)->createFromHold($lease->token, [
            'first_name' => 'New', 'last_name' => 'Customer', 'email' => 'new-customer@example.test',
        ])->booking;

        $this->assertNotNull($created->appointment->staffing_snapshotted_at_utc);
        $this->assertSame(1, StaffingRequest::where('appointment_id', $created->appointment_id)->count());
        $this->assertSame(0, StaffingRequest::where('appointment_id', $c['appointment']->getKey())->count());
        $this->assertSame(3, $c['group']->members()->count());
        $this->assertSame(2, $c['type']->resources()->count());
    }

    public function test_rescheduling_closes_old_requests_and_requires_new_consent(): void
    {
        $c = $this->context(initial: 0);
        $invite = $this->service()->invite($c['request'], $c['resources'][2]);
        $this->service()->respond($invite, 'accepted');
        $start = $c['appointment']->starts_at_utc->addDay();
        $lease = app(PublicBookingHoldService::class)->acquire($c['type']->fresh(['organization', 'resources']), $start, 60, 'UTC', 1);
        $moved = app(BookingRescheduleService::class)->applyFromHold($c['booking']->fresh(), $lease->token, false);

        $this->assertNotSame($c['appointment']->getKey(), $moved->appointment_id);
        $this->assertSame('closed', $c['request']->fresh()->status);
        $new = StaffingRequest::where('appointment_id', $moved->appointment_id)->firstOrFail();
        $this->assertSame(0, $new->filledCount());
        $this->assertFalse($moved->appointment->resources()->whereKey($c['resources'][2]->getKey())->exists());
    }

    private function service(): StaffingService
    {
        return app(StaffingService::class);
    }

    private function invitationFor(array $context, int $index): StaffingInvitation
    {
        return $context['request']->invitations()->where('resource_id', $context['resources'][$index]->getKey())->firstOrFail();
    }

    private function declineConfigured(array $context): void
    {
        foreach ($context['request']->invitations()->where('origin', 'configured')->get() as $invite) {
            $this->service()->respond($invite, 'declined');
        }
    }

    private function assertRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('The stale or ineligible staffing operation should have been rejected.');
        } catch (RuntimeException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }

    private function personResource(Organization $organization, string $name): Resource
    {
        $user = User::factory()->create();
        return Resource::create([
            'organization_id' => $organization->getKey(), 'person_id' => $user->person_id,
            'type' => 'person', 'name' => $name, 'timezone' => 'UTC',
            'is_active' => true, 'is_required_by_default' => false,
        ]);
    }

    /** @return array<string,mixed> */
    private function context(string $mode = 'manual', int $minimum = 0, int $desired = 1, int $initial = 2, bool $snapshot = true, bool $activate = true): array
    {
        $organization = Organization::factory()->create(['timezone' => 'UTC', 'currency' => 'CAD']);
        app(AvailabilityScheduleService::class)->save($organization, AvailabilityScope::Organization, $organization, 'UTC', true,
            array_map(fn (int $day): array => ['weekday' => $day, 'start_time' => '00:00', 'end_time' => '23:59'], range(0, 6)));
        $type = AppointmentType::create([
            'organization_id' => $organization->getKey(), 'name' => 'Photo session', 'slug' => 'photo-session',
            'visibility' => 'public', 'attendance_mode' => 'single', 'capacity' => 1,
            'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60, 'start_interval_minutes' => 60,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'pricing_mode' => 'free',
            'email_verification_mode' => 'none', 'requires_resource_confirmation' => true, 'is_active' => true,
        ]);
        $resources = array_map(fn (int $i): Resource => $this->personResource($organization, 'Help'.$i), [1, 2, 3]);
        $group = ResourceGroup::create([
            'organization_id' => $organization->getKey(), 'name' => 'Help', 'is_active' => true,
            'escalation_mode' => $mode, 'response_timeout_minutes' => 120, 'cutoff_minutes' => 60, 'max_invitations' => 20,
        ]);
        foreach ($resources as $i => $resource) {
            $group->members()->attach($resource->getKey(), ['priority' => $i + 1, 'automatic_eligible' => true]);
        }
        $rule = AppointmentTypeStaffingGroup::create([
            'appointment_type_id' => $type->getKey(), 'resource_group_id' => $group->getKey(),
            'minimum_staff' => $minimum, 'desired_staff' => $desired,
        ]);
        $start = CarbonImmutable::now('UTC')->addDays(2)->setTime(14, 0);
        $appointment = Appointment::create([
            'organization_id' => $organization->getKey(), 'appointment_type_id' => $type->getKey(),
            'starts_at_utc' => $start, 'ends_at_utc' => $start->addHour(),
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->addHour(),
            'scheduling_timezone' => 'UTC', 'duration_value' => 60, 'capacity' => 1, 'status' => 'scheduled',
        ]);
        foreach (array_slice($resources, 0, $initial) as $resource) {
            $type->resources()->attach($resource->getKey(), ['is_required' => false, 'requirement_mode' => 'optional']);
            $rule->initialResources()->attach($resource->getKey());
            $appointment->resources()->attach($resource->getKey(), ['is_required' => false]);
        }
        $contact = OrganizationContact::create([
            'organization_id' => $organization->getKey(), 'first_name' => 'Client', 'last_name' => 'One', 'email' => 'client@example.test',
        ]);
        $booking = Booking::create([
            'organization_id' => $organization->getKey(), 'appointment_id' => $appointment->getKey(),
            'appointment_type_id' => $type->getKey(), 'organization_contact_id' => $contact->getKey(),
            'reference' => 'ONDEMAND0001', 'status' => 'pending_staff_confirmation', 'attendee_count' => 1,
            'booking_timezone' => 'UTC', 'base_price_minor' => 0, 'price_minor' => 0, 'currency' => 'CAD',
            'first_name' => 'Client', 'last_name' => 'One', 'email' => 'client@example.test', 'email_normalized' => 'client@example.test',
            'manage_token_hash' => random_bytes(32), 'requires_resource_confirmation' => true,
        ]);
        if ($snapshot) {
            $this->service()->snapshot($appointment);
        }
        if ($activate) {
            app(BookingWorkflowService::class)->refreshStatus($booking);
        }
        $request = StaffingRequest::where('appointment_id', $appointment->getKey())->first();
        return compact('organization', 'type', 'appointment', 'booking', 'resources', 'group', 'rule', 'request');
    }
}
