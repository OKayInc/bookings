<?php

namespace Tests\Feature;

use App\Domain\Availability\AvailabilityScheduleService;
use App\Domain\Availability\AvailabilityService;
use App\Domain\Availability\BookingHoldService;
use App\Domain\Bookings\BookingWorkflowService;
use App\Domain\Bookings\ResourceConfirmationService;
use App\Enums\AvailabilityScope;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Enums\ResourceConfirmationStatus;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Booking;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\OrganizationMembership;
use App\Models\Resource;
use App\Models\ResourceConfirmation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ReplacementResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_replacement_group_requires_two_selected_resources_and_is_persisted(): void
    {
        [$owner, $organization] = $this->ownerContext();
        $first = $this->resource($organization, 'First photographer');
        $second = $this->resource($organization, 'Second photographer');
        $this->assertFalse($first->usesQuantityInventory());
        $this->assertFalse($second->usesQuantityInventory());

        $this->actingAs($owner)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->from(route('appointment-types.create'))
            ->post(route('appointment-types.store'), $this->validTypePayload() + [
                'resource_uuids' => [$first->uuid],
                'resource_requirement_modes' => [$first->uuid => 'replacement'],
                'resource_replacement_groups' => [$first->uuid => 'Photographer'],
            ])
            ->assertRedirect(route('appointment-types.create'))
            ->assertSessionHasErrors('resource_uuids');

        $this->actingAs($owner)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('appointment-types.store'), $this->validTypePayload() + [
                'resource_uuids' => [$first->uuid, $second->uuid],
                'resource_requirement_modes' => [
                    $first->uuid => 'replacement',
                    $second->uuid => 'replacement',
                ],
                'resource_replacement_groups' => [
                    $first->uuid => 'Photographer',
                    $second->uuid => ' photographer ',
                ],
            ])
            ->assertRedirect(route('appointment-types.index'));

        $type = AppointmentType::where('name', 'Replacement Session')->firstOrFail();
        $this->assertCount(2, $type->resources);
        foreach ($type->resources as $resource) {
            $this->assertSame('replacement', $resource->pivot->requirement_mode);
            $this->assertTrue((bool) $resource->pivot->is_required);
            $this->assertSame('Photographer', $resource->pivot->replacement_group);
        }
    }

    public function test_slot_and_hold_use_an_available_member_instead_of_requiring_every_replacement(): void
    {
        [$type, $first, $second] = $this->scheduledReplacementType();
        $startsAt = CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc();
        $endsAt = $startsAt->addHour();

        $appointment = Appointment::create([
            'organization_id' => $type->organization_id,
            'appointment_type_id' => $type->getKey(),
            'starts_at_utc' => $startsAt,
            'ends_at_utc' => $endsAt,
            'blocked_starts_at_utc' => $startsAt,
            'blocked_ends_at_utc' => $endsAt,
            'scheduling_timezone' => 'America/Toronto',
            'duration_value' => 60,
            'capacity' => 1,
            'status' => 'scheduled',
        ]);
        $appointment->resources()->attach($first->getKey(), [
            'is_required' => true,
            'replacement_group' => 'Photographer',
        ]);

        $slots = app(AvailabilityService::class)->slots(
            $type->fresh(['organization', 'resources']),
            CarbonImmutable::parse('2026-08-31 00:00', 'America/Toronto')->utc(),
            CarbonImmutable::parse('2026-09-01 00:00', 'America/Toronto')->utc(),
            null,
            'America/Toronto',
        );
        $this->assertSame(['09:00', '10:00', '11:00'], array_map(
            fn ($slot): string => $slot->startsAtUtc->setTimezone('America/Toronto')->format('H:i'),
            $slots,
        ));

        $lease = app(BookingHoldService::class)->acquire(
            $type->fresh(['organization', 'resources']),
            $startsAt,
            null,
            'America/Toronto',
            10,
        );
        $this->assertCount(1, $lease->hold->resources);
        $held = $lease->hold->resources->firstOrFail();
        $this->assertTrue(hash_equals($second->getKey(), $held->getKey()));
        $this->assertTrue((bool) $held->pivot->is_required);
        $this->assertSame('Photographer', $held->pivot->replacement_group);
    }

    public function test_hold_reserves_one_random_unmanaged_resource(): void
    {
        [$type, $first, $second] = $this->scheduledReplacementType();

        $lease = app(BookingHoldService::class)->acquire(
            $type->fresh(['organization', 'resources']),
            CarbonImmutable::parse('2026-08-31 10:00', 'America/Toronto')->utc(),
            null,
            'America/Toronto',
            10,
        );

        $this->assertCount(1, $lease->hold->resources);
        $this->assertContains($lease->hold->resources->first()->uuid, [$first->uuid, $second->uuid]);
        foreach ($lease->hold->resources as $resource) {
            $this->assertTrue((bool) $resource->pivot->is_required);
            $this->assertSame('Photographer', $resource->pivot->replacement_group);
        }
    }

    public function test_one_decline_keeps_booking_pending_and_other_acceptance_confirms_it(): void
    {
        Notification::fake();
        [$booking, $first, $second] = $this->bookingWithReplacementEmployees();
        $workflow = app(BookingWorkflowService::class);
        $confirmations = app(ResourceConfirmationService::class);

        $workflow->refreshStatus($booking->load(['appointmentType', 'contractSubmissions', 'appointment.resources.person']));
        $firstConfirmation = ResourceConfirmation::where('resource_id', $first->getKey())->firstOrFail();
        $secondConfirmation = ResourceConfirmation::where('resource_id', $second->getKey())->firstOrFail();

        $confirmations->respond($firstConfirmation, ResourceConfirmationStatus::Declined, 'Unavailable.');
        $workflow->refreshStatus($booking->fresh(['appointmentType', 'contractSubmissions', 'appointment.resources.person']));
        $this->assertSame('pending_staff_confirmation', $booking->fresh()->status->value);

        $confirmations->respond($secondConfirmation, ResourceConfirmationStatus::Accepted, 'Available.');
        $workflow->refreshStatus($booking->fresh(['appointmentType', 'contractSubmissions', 'appointment.resources.person']));

        $this->assertSame('confirmed', $booking->fresh()->status->value);
        $assigned = $booking->appointment->fresh('resources')->resources;
        $this->assertCount(1, $assigned);
        $this->assertTrue(hash_equals($second->getKey(), $assigned->firstOrFail()->getKey()));
    }

    public function test_first_acceptance_supersedes_and_releases_other_candidates(): void
    {
        Notification::fake();
        [$booking, $first, $second] = $this->bookingWithReplacementEmployees();
        $workflow = app(BookingWorkflowService::class);
        $workflow->refreshStatus($booking->load(['appointmentType', 'contractSubmissions', 'appointment.resources.person']));

        $firstConfirmation = ResourceConfirmation::where('resource_id', $first->getKey())->firstOrFail();
        app(ResourceConfirmationService::class)->respond($firstConfirmation, ResourceConfirmationStatus::Accepted, null);
        $workflow->refreshStatus($booking->fresh(['appointmentType', 'contractSubmissions', 'appointment.resources.person']));

        $this->assertSame('confirmed', $booking->fresh()->status->value);
        $this->assertSame(
            'superseded',
            ResourceConfirmation::where('resource_id', $second->getKey())->firstOrFail()->status->value,
        );
        $this->assertTrue($booking->appointment->fresh('resources')->resources->contains(
            fn (Resource $resource): bool => hash_equals($resource->getKey(), $first->getKey()),
        ));
        $this->assertFalse($booking->appointment->fresh('resources')->resources->contains(
            fn (Resource $resource): bool => hash_equals($resource->getKey(), $second->getKey()),
        ));
    }

    public function test_all_replacement_candidates_declining_declines_the_booking(): void
    {
        Notification::fake();
        [$booking] = $this->bookingWithReplacementEmployees();
        $workflow = app(BookingWorkflowService::class);
        $confirmations = app(ResourceConfirmationService::class);
        $workflow->refreshStatus($booking->load(['appointmentType', 'contractSubmissions', 'appointment.resources.person']));

        foreach (ResourceConfirmation::all() as $confirmation) {
            $confirmations->respond($confirmation, ResourceConfirmationStatus::Declined, null);
            $workflow->refreshStatus($booking->fresh(['appointmentType', 'contractSubmissions', 'appointment.resources.person']));
        }

        $this->assertSame('declined', $booking->fresh()->status->value);
    }

    public function test_only_an_active_member_account_can_approve_a_physical_resource(): void
    {
        [$owner, $organization] = $this->ownerContext();
        $this->actingAs($owner)->withSession(['active_organization_uuid' => $organization->uuid]);
        $data = ['name' => 'Chair', 'type' => 'equipment', 'is_active' => '1'];
        $this->post(route('resources.store'), $data + ['responsible_user_uuid' => User::factory()->create()->uuid])
            ->assertSessionHasErrors('responsible_user_uuid');
        $this->post(route('resources.store'), $data + ['responsible_user_uuid' => $owner->uuid])
            ->assertRedirect(route('resources.index'));
        $chair = Resource::where('name', 'Chair')->sole();
        $this->assertNull($chair->person_id);
        $this->assertTrue($chair->responsibleUser->is($owner));
        $this->get(route('resources.edit', $chair))->assertOk()->assertSee('responsible_user_uuid');
        $this->put(route('resources.update', $chair), $data + ['responsible_user_uuid' => ''])->assertSessionHasNoErrors();
        $this->assertNull($chair->fresh()->responsible_user_id);
    }

    private function manager(Organization $organization): User
    {
        $user = User::factory()->create();
        OrganizationMembership::create([
            'organization_id' => $organization->getKey(), 'person_id' => $user->person_id,
            'role' => MembershipRole::Employee, 'status' => MembershipStatus::Active,
        ]);

        return $user;
    }

    private function reserve(AppointmentType $type): Booking
    {
        $lease = app(BookingHoldService::class)->acquire(
            $type->fresh(['organization', 'resources']),
            CarbonImmutable::parse('2026-08-31 10:00', 'America/Toronto')->utc(), 60, 'America/Toronto',
        );

        return app(\App\Domain\Bookings\BookingCreationService::class)->createFromHold($lease->token, [
            'first_name' => 'Salon', 'last_name' => 'Client', 'email' => 'salon@example.test',
        ])->booking->fresh();
    }

    public function test_automatic_selection_excludes_managed_resources_and_sends_no_requests(): void
    {
        Notification::fake();
        [$type, $managed, $free] = $this->scheduledReplacementType();
        $managed->update(['responsible_user_id' => $this->manager($type->organization)->getKey()]);
        $other = $this->resource($type->organization, 'Third chair');
        $this->attachReplacementGroup($type, [$other]);
        $booking = $this->reserve($type);
        $this->assertSame('confirmed', $booking->status->value);
        $this->assertContains($booking->appointment->resources->sole()->uuid, [$free->uuid, $other->uuid]);
        $this->assertCount(0, $booking->resourceConfirmations);
        Notification::assertSentOnDemandTimes(\App\Notifications\StaffConfirmationRequestEmail::class, 0);
    }

    public function test_individual_approval_is_independent_of_employee_confirmation_and_uses_account_email(): void
    {
        Notification::fake();
        [$type, $chair, $other] = $this->scheduledReplacementType();
        $manager = $this->manager($type->organization);
        $chair->update(['responsible_user_id' => $manager->getKey()]);
        $type->resources()->detach($other->getKey());
        $type->resources()->updateExistingPivot($chair->getKey(), [
            'replacement_group' => null, 'requirement_mode' => 'required',
        ]);
        $staff = $this->resource($type->organization, 'Stylist', $manager);
        $type->resources()->attach($staff->getKey(), ['is_required' => true, 'requirement_mode' => 'required']);
        $booking = $this->reserve($type);
        $this->assertFalse($booking->requires_resource_confirmation);
        $this->assertSame('pending_staff_confirmation', $booking->status->value);
        $request = $booking->resourceConfirmations->sole();
        $this->assertTrue($request->resource->is($chair));
        Notification::assertSentOnDemand(\App\Notifications\StaffConfirmationRequestEmail::class,
            fn ($mail, $channels, $recipient) => $recipient->routes['mail'] === $manager->email
                && str_contains($mail->toMail($recipient)->subject, $chair->name));
        app(ResourceConfirmationService::class)->respond($request, ResourceConfirmationStatus::Declined, null);
        $this->assertSame('declined', app(BookingWorkflowService::class)->refreshStatus($booking->fresh())->value);
    }

    public function test_same_manager_receives_separate_requests_and_first_acceptance_wins(): void
    {
        Notification::fake();
        [$type, $first, $second] = $this->scheduledReplacementType();
        $manager = $this->manager($type->organization);
        foreach ([$first, $second] as $chair) {
            $chair->update(['responsible_user_id' => $manager->getKey()]);
        }
        $booking = $this->reserve($type);
        $this->assertSame('pending_staff_confirmation', $booking->status->value);
        app(BookingWorkflowService::class)->refreshStatus($booking->fresh());
        Notification::assertSentOnDemandTimes(\App\Notifications\StaffConfirmationRequestEmail::class, 2);
        [$winner, $late] = $booking->resourceConfirmations->all();
        $service = app(ResourceConfirmationService::class);
        $service->respond($winner, ResourceConfirmationStatus::Accepted, null);
        $this->assertSame('confirmed', app(BookingWorkflowService::class)->refreshStatus($booking->fresh())->value);
        $this->assertTrue($booking->appointment->resources->sole()->is($winner->resource));
        $this->assertSame(ResourceConfirmationStatus::Superseded, $late->fresh()->status);
        $this->expectException(\RuntimeException::class);
        $service->respond($late, ResourceConfirmationStatus::Accepted, null);
    }

    public function test_all_managers_must_decline_to_fail_a_group(): void
    {
        Notification::fake();
        [$type, $first, $second] = $this->scheduledReplacementType();
        foreach ([$first, $second] as $chair) {
            $chair->update(['responsible_user_id' => $this->manager($type->organization)->getKey()]);
        }
        $booking = $this->reserve($type);
        [$one, $two] = $booking->resourceConfirmations->all();
        $this->assertNotSame($one->person_id, $two->person_id);
        $service = app(ResourceConfirmationService::class);
        $service->respond($one, ResourceConfirmationStatus::Declined, null);
        $this->assertSame('pending_staff_confirmation', app(BookingWorkflowService::class)->refreshStatus($booking->fresh())->value);
        $service->respond($two, ResourceConfirmationStatus::Declined, null);
        $this->assertSame('declined', app(BookingWorkflowService::class)->refreshStatus($booking->fresh())->value);
    }

    public function test_busy_unmanaged_chair_falls_back_to_managed_chair_then_rescheduling_reselects(): void
    {
        Notification::fake();
        [$type, $managed, $automatic] = $this->scheduledReplacementType();
        $managed->update(['responsible_user_id' => $this->manager($type->organization)->getKey()]);
        $start = CarbonImmutable::parse('2026-08-31 10:00', 'America/Toronto')->utc();
        $busy = Appointment::create([
            'organization_id' => $type->organization_id, 'appointment_type_id' => $type->getKey(),
            'starts_at_utc' => $start, 'ends_at_utc' => $start->addHour(),
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->addHour(),
            'scheduling_timezone' => 'America/Toronto', 'duration_value' => 60,
            'capacity' => 1, 'status' => 'scheduled',
        ]);
        $busy->resources()->attach($automatic->getKey(), ['is_required' => true]);
        $booking = $this->reserve($type);
        $this->assertTrue($booking->resourceConfirmations->sole()->resource->is($managed));
        $lease = app(BookingHoldService::class)->acquire($type, $start->addHour(), 60, 'America/Toronto');
        $moved = app(\App\Domain\Bookings\BookingRescheduleService::class)->applyFromHold($booking, $lease->token, false);
        $this->assertTrue($moved->appointment->resources->sole()->is($automatic));
        $this->assertCount(0, $moved->resourceConfirmations);
        $this->assertSame('confirmed', $moved->status->value);
        Notification::assertSentOnDemandTimes(\App\Notifications\StaffConfirmationRequestEmail::class, 1);
    }

    public function test_new_manager_does_not_change_an_existing_individual_reservation(): void
    {
        Notification::fake();
        [$type, $room, $other] = $this->scheduledReplacementType();
        $type->resources()->detach($other->getKey());
        $type->resources()->updateExistingPivot($room->getKey(), [
            'replacement_group' => null, 'requirement_mode' => 'required',
        ]);
        $room->update(['type' => 'room']);
        $booking = $this->reserve($type);
        $this->assertTrue($booking->appointment->resources->sole()->is($room));
        $room->update(['responsible_user_id' => $this->manager($type->organization)->getKey()]);
        $this->assertSame('confirmed', app(BookingWorkflowService::class)->refreshStatus($booking->fresh())->value);
        $this->assertCount(0, $booking->resourceConfirmations);
        Notification::assertSentOnDemandTimes(\App\Notifications\StaffConfirmationRequestEmail::class, 0);
    }

    private function scheduledReplacementType(): array
    {
        $organization = Organization::factory()->create(['timezone' => 'America/Toronto']);
        $type = $this->type($organization);
        $first = $this->resource($organization, 'First photographer');
        $second = $this->resource($organization, 'Second photographer');
        $this->attachReplacementGroup($type, [$first, $second]);
        app(AvailabilityScheduleService::class)->save(
            $organization,
            AvailabilityScope::Organization,
            $organization,
            'America/Toronto',
            true,
            [['weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00']],
        );

        return [$type->fresh(['organization', 'resources']), $first, $second];
    }

    private function bookingWithReplacementEmployees(): array
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-28 12:00 UTC'));
        $organization = Organization::factory()->create(['timezone' => 'America/Toronto']);
        $type = $this->type($organization, true);
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();
        foreach ([$firstUser, $secondUser] as $user) {
            OrganizationMembership::create([
                'organization_id' => $organization->getKey(),
                'person_id' => $user->person_id,
                'role' => MembershipRole::Employee,
                'status' => MembershipStatus::Active,
            ]);
        }
        $first = $this->resource($organization, 'First photographer', $firstUser);
        $second = $this->resource($organization, 'Second photographer', $secondUser);
        $this->attachReplacementGroup($type, [$first, $second]);

        $startsAt = CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc();
        $appointment = Appointment::create([
            'organization_id' => $organization->getKey(),
            'appointment_type_id' => $type->getKey(),
            'starts_at_utc' => $startsAt,
            'ends_at_utc' => $startsAt->addHour(),
            'blocked_starts_at_utc' => $startsAt,
            'blocked_ends_at_utc' => $startsAt->addHour(),
            'scheduling_timezone' => 'America/Toronto',
            'duration_value' => 60,
            'capacity' => 1,
            'status' => 'scheduled',
        ]);
        foreach ([$first, $second] as $resource) {
            $appointment->resources()->attach($resource->getKey(), [
                'is_required' => true,
                'replacement_group' => 'Photographer',
            ]);
        }
        $contact = OrganizationContact::create([
            'organization_id' => $organization->getKey(),
            'first_name' => 'Client',
            'last_name' => 'One',
            'email' => 'client@example.test',
        ]);
        $booking = Booking::create([
            'organization_id' => $organization->getKey(),
            'appointment_id' => $appointment->getKey(),
            'appointment_type_id' => $type->getKey(),
            'organization_contact_id' => $contact->getKey(),
            'reference' => 'REPLACE00001',
            'status' => 'pending_staff_confirmation',
            'attendee_count' => 1,
            'booking_timezone' => 'America/Toronto',
            'base_price_minor' => 0,
            'price_minor' => 0,
            'currency' => 'CAD',
            'first_name' => 'Client',
            'last_name' => 'One',
            'email' => 'client@example.test',
            'email_normalized' => 'client@example.test',
            'manage_token_hash' => random_bytes(32),
            'requires_resource_confirmation' => true,
        ]);

        return [$booking, $first, $second];
    }

    private function type(Organization $organization, bool $requiresConfirmation = false): AppointmentType
    {
        return AppointmentType::create([
            'organization_id' => $organization->getKey(),
            'name' => 'Replacement Session',
            'slug' => 'replacement-session',
            'visibility' => 'public',
            'attendance_mode' => 'single',
            'capacity' => 1,
            'duration_mode' => 'fixed',
            'duration_unit' => 'minute',
            'duration_value' => 60,
            'start_interval_minutes' => 60,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
            'pricing_mode' => 'free',
            'email_verification_mode' => 'none',
            'requires_resource_confirmation' => $requiresConfirmation,
            'is_active' => true,
        ]);
    }

    private function resource(Organization $organization, string $name, ?User $user = null): Resource
    {
        return Resource::create([
            'organization_id' => $organization->getKey(),
            'person_id' => $user?->person_id,
            'type' => $user === null ? 'equipment' : 'person',
            'name' => $name,
            'timezone' => 'America/Toronto',
            'is_active' => true,
            'is_required_by_default' => true,
        ]);
    }

    /** @param list<Resource> $resources */
    private function attachReplacementGroup(AppointmentType $type, array $resources): void
    {
        foreach ($resources as $resource) {
            $type->resources()->attach($resource->getKey(), [
                'is_required' => true,
                'requirement_mode' => 'replacement',
                'replacement_group' => 'Photographer',
            ]);
        }
    }

    private function ownerContext(): array
    {
        $owner = User::factory()->create();
        $organization = Organization::factory()->create(['currency' => 'CAD']);
        OrganizationMembership::create([
            'organization_id' => $organization->getKey(),
            'person_id' => $owner->person_id,
            'role' => MembershipRole::Owner,
            'status' => MembershipStatus::Active,
        ]);

        return [$owner, $organization];
    }

    private function validTypePayload(): array
    {
        return [
            'name' => 'Replacement Session',
            'visibility' => 'public',
            'attendance_mode' => 'single',
            'duration_mode' => 'fixed',
            'duration_unit' => 'minute',
            'duration_value' => 60,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
            'pricing_mode' => 'free',
            'is_active' => '1',
        ];
    }
}
