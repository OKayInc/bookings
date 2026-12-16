<?php

namespace Tests\Feature;

use App\Domain\Availability\AvailabilityScheduleService;
use App\Domain\Availability\BookableSlot;
use App\Domain\Bookings\BookingCancellationService;
use App\Domain\Bookings\BookingCreationService;
use App\Domain\Bookings\BookingPolicyService;
use App\Domain\Bookings\BookingRestorationService;
use App\Domain\Bookings\PublicBookingHoldService;
use App\Domain\Bookings\PublicBookingAvailabilityService;
use App\Domain\Tickets\TicketEventService;
use App\Domain\Payments\PaymentStateService;
use App\Enums\AvailabilityScope;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Models\AppointmentType;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Ticket;
use App\Models\PaymentTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TicketingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_ticketed_event_configuration_supports_optional_section_seats(): void
    {
        [$user, $organization] = $this->ownerContext();

        $response = $this->actingAs($user)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('appointment-types.store'), $this->configuration([
                'ticket_seating_scheme' => 'section_seat',
                'ticket_seat_optional' => '1',
                'capacity' => 4,
                'pricing_mode' => 'per_attendee',
                'attendee_pricing_mode' => 'flat',
                'attendee_price' => '25.00',
                'ticket_seat_blocks' => [
                    ['section' => 'Floor', 'first_seat' => 1, 'last_seat' => 2, 'quantity' => null, 'seat_fee' => '10.00'],
                    ['section' => 'Balcony', 'first_seat' => null, 'last_seat' => null, 'quantity' => 2],
                ],
            ]));

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('appointment-types.index'));

        $type = AppointmentType::where('name', 'Ticketed Concert')->firstOrFail();
        $this->assertTrue($type->ticketing_enabled);
        $this->assertSame('group', $type->attendance_mode->value);
        $this->assertSame('fixed', $type->duration_mode->value);
        $this->assertSame(60, $type->show_start_offset_minutes);
        $this->assertSame(180, $type->show_end_offset_minutes);
        $this->assertSame('section_seat', $type->ticket_seating_scheme->value);
        $this->assertTrue($type->ticket_seat_optional);
        $this->assertSame(1000, $type->ticket_seat_blocks[0]['seat_fee_minor']);
        $this->assertSame(0, $type->ticket_seat_blocks[1]['seat_fee_minor']);
        $this->assertSame(2, $type->ticket_seat_blocks[1]['quantity']);
    }

    public function test_ticket_configuration_rejects_single_variable_and_non_ticket_pricing_modes(): void
    {
        [$user, $organization] = $this->ownerContext();

        $this->actingAs($user)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('appointment-types.store'), $this->configuration([
                'attendance_mode' => 'single',
                'duration_mode' => 'variable',
                'minimum_duration_value' => 1,
                'maximum_duration_value' => 4,
                'duration_increment_value' => 1,
                'pricing_mode' => 'fixed',
                'fixed_price' => '100.00',
            ]))
            ->assertSessionHasErrors(['attendance_mode', 'duration_mode', 'pricing_mode']);

        $this->assertSame(0, AppointmentType::count());
    }

    public function test_free_ticket_configuration_rejects_seating_fees(): void
    {
        [$user, $organization] = $this->ownerContext();

        $this->actingAs($user)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('appointment-types.store'), $this->configuration([
                'capacity' => 2,
                'ticket_seating_scheme' => 'section_seat',
                'ticket_seat_blocks' => [
                    ['section' => 'Floor', 'first_seat' => 1, 'last_seat' => 2, 'seat_fee' => '5.00'],
                ],
            ]))
            ->assertSessionHasErrors('ticket_seat_blocks');

        $this->assertSame(0, AppointmentType::count());
    }

    public function test_ticket_configuration_rejects_times_outside_booking_and_inventory_mismatch(): void
    {
        [$user, $organization] = $this->ownerContext();

        $response = $this->actingAs($user)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('appointment-types.store'), $this->configuration([
                'show_start_offset_minutes' => 300,
                'ticket_seating_scheme' => 'row_seat',
                'capacity' => 5,
                'ticket_seat_blocks' => [
                    ['row' => 'A', 'first_seat' => 1, 'last_seat' => 4],
                ],
            ]));

        $response->assertSessionHasErrors(['show_start_offset_minutes', 'ticket_seat_blocks']);
        $this->assertSame(0, AppointmentType::count());
    }

    public function test_booking_issues_one_numbered_ticket_per_attendee_and_check_in_is_single_use(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-24 12:00 UTC'));
        [, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization, ['capacity' => 5]);
        $this->availability($organization);
        $start = CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc();

        $first = $this->book($type, $start, 2, 'first@example.test');
        $this->assertSame('confirmed', $first->status->value);
        $this->assertTrue($first->appointment->ticketing_enabled);
        $this->assertSame('2026-08-31 10:00', $first->appointment->show_starts_at_utc->setTimezone('America/Toronto')->format('Y-m-d H:i'));
        $this->assertSame('2026-08-31 11:00', $first->appointment->show_ends_at_utc->setTimezone('America/Toronto')->format('Y-m-d H:i'));
        $this->assertSame(['1', '2'], $first->tickets->pluck('seat_label')->all());
        $this->assertSame(['issued', 'issued'], $first->tickets->pluck('status')->map->value->all());
        $this->assertCount(2, $first->tickets->pluck('code')->unique());
        $this->assertCount(2, $first->tickets->pluck('uuid')->unique());

        $second = $this->book($type->fresh(['organization', 'resources']), $start, 2, 'second@example.test');
        $this->assertTrue($second->appointment->is($first->appointment));
        $this->assertSame(['3', '4'], $second->tickets->pluck('seat_label')->all());

        $employee = User::factory()->create();
        OrganizationMembership::create([
            'organization_id' => $organization->getKey(),
            'person_id' => $employee->person_id,
            'role' => MembershipRole::Employee,
            'status' => MembershipStatus::Active,
        ]);
        $ticket = $first->tickets->first();
        $this->actingAs($employee)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('tickets.check-in'), ['code' => strtolower($ticket->code)])
            ->assertSessionHas('success');
        $this->assertSame('checked_in', $ticket->fresh()->status->value);
        $this->assertSame($employee->person_id, $ticket->fresh()->checked_in_by_person_id);
        $this->actingAs($employee)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->get(route('tickets.show', [$first, $ticket]))
            ->assertOk()
            ->assertSee($ticket->code)
            ->assertSee('<svg', false);
        $policy = app(BookingPolicyService::class);
        $this->assertFalse($policy->canReschedule($first));
        $this->assertSame('A booking with checked-in tickets cannot be rescheduled.', $policy->reschedulingStatus($first));
        $this->assertSame('Cancellation is available.', $policy->cancellationStatus($first));

        $this->actingAs($employee)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('tickets.check-in'), ['code' => $ticket->code])
            ->assertSessionHas('error');
        $this->assertSame(1, Ticket::where('status', 'checked_in')->count());
    }

    public function test_cancelled_tickets_are_voided_and_their_seats_can_be_sold_again(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-24 12:00 UTC'));
        [, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization, ['capacity' => 4]);
        $this->availability($organization);
        $start = CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc();

        $first = $this->book($type, $start, 2, 'first@example.test');
        $second = $this->book($type->fresh(['organization', 'resources']), $start, 2, 'second@example.test');
        app(BookingCancellationService::class)->cancelByStaff($second->load('appointment'));

        $this->assertSame(['voided', 'voided'], $second->tickets()->get()->pluck('status')->map->value->all());
        $this->assertSame([null, null], $second->tickets()->get()->pluck('seat_key')->all());

        $replacement = $this->book($type->fresh(['organization', 'resources']), $start, 2, 'replacement@example.test');
        $this->assertSame(['3', '4'], $replacement->tickets->pluck('seat_label')->all());
        $this->assertSame(6, Ticket::count());
        $this->assertSame(['1', '2'], $first->tickets->pluck('seat_label')->all());
    }

    public function test_restoration_keeps_ticket_codes_and_free_original_seats_without_taking_a_held_seat(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow('2026-08-24 12:00 UTC');
        [$user, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization, ['capacity' => 4]);
        $this->availability($organization);
        $start = CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc();
        $booking = $this->book($type, $start, 2, 'first@example.test');
        $original = $booking->tickets->keyBy('seat_label');
        $other = $this->book($type, $start, 1, 'second@example.test');
        app(BookingCancellationService::class)->cancelByStaff($booking);
        $hold = app(PublicBookingHoldService::class)->acquire($type, $start, 180, 'America/Toronto', 1)->hold;
        $this->assertSame('1', $hold->ticket_seats[0]['seat_label']);

        app(BookingRestorationService::class)->restore($booking->fresh(), $user->person);

        $restored = $booking->tickets()->get()->keyBy('code');
        $this->assertSame(['issued', 'issued'], $restored->pluck('status')->map->value->all());
        $this->assertSame('seat:4', $restored[$original[1]->code]->seat_key);
        $this->assertSame('seat:2', $restored[$original[2]->code]->seat_key);
        $this->assertSame('seat:3', $other->tickets()->first()->seat_key);
    }

    public function test_restoration_rejects_a_different_seating_fee_even_with_capacity_remaining(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow('2026-08-24 12:00 UTC');
        [$user, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization, [
            'capacity' => 3, 'ticket_seating_scheme' => 'section_seat',
            'ticket_seat_blocks' => [
                ['section' => 'Floor', 'row' => null, 'first_seat' => 1, 'last_seat' => 1, 'quantity' => 1, 'seat_fee_minor' => 500],
                ['section' => 'Balcony', 'row' => null, 'first_seat' => 1, 'last_seat' => 2, 'quantity' => 2, 'seat_fee_minor' => 0],
            ],
            'pricing_mode' => 'per_attendee', 'attendee_pricing_mode' => 'flat', 'attendee_price_minor' => 2000,
        ]);
        $this->availability($organization);
        $start = CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc();
        $booking = $this->book($type, $start, 1, 'floor@example.test');
        $this->book($type, $start, 1, 'balcony@example.test');
        app(BookingCancellationService::class)->cancelByStaff($booking);
        $this->book($type, $start, 1, 'replacement@example.test');

        try {
            app(BookingRestorationService::class)->restore($booking->fresh(), $user->person);
            $this->fail('Restored a ticket at a different price.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('original ticket prices', $exception->getMessage());
        }
        $this->assertSame('cancelled', $booking->fresh()->status->value);
        $this->assertSame('voided', $booking->tickets()->first()->status->value);
    }

    public function test_restoration_cannot_reissue_a_ticket_that_was_checked_in_before_cancellation(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow('2026-08-24 12:00 UTC');
        [$user, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization);
        $this->availability($organization);
        $start = CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc();
        $booking = $this->book($type, $start, 1, 'used@example.test');
        $booking->tickets->first()->update(['status' => 'checked_in', 'checked_in_at_utc' => now('UTC')]);
        app(BookingCancellationService::class)->cancelByStaff($booking);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unused, voided tickets');
        app(BookingRestorationService::class)->restore($booking->fresh(), $user->person);
    }

    public function test_ticket_inventory_definition_is_locked_while_a_future_event_has_bookings(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-24 12:00 UTC'));
        [$user, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization, ['capacity' => 5]);
        $this->availability($organization);
        $this->book(
            $type,
            CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc(),
            1,
            'locked@example.test',
        );

        $this->actingAs($user)
            ->withSession(['active_organization_uuid' => $organization->uuid])
            ->put(route('appointment-types.update', $type), $this->configuration([
                'name' => $type->name,
                'capacity' => 6,
                'duration_value' => 180,
                'show_end_offset_minutes' => 120,
            ]))
            ->assertSessionHasErrors('ticketing_enabled');

        $this->assertSame(5, $type->fresh()->capacity);
    }

    public function test_paid_ticket_becomes_issued_after_an_exact_payment_capture(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-24 12:00 UTC'));
        [, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization, [
            'capacity' => 2,
            'pricing_mode' => 'per_attendee',
            'attendee_pricing_mode' => 'flat',
            'attendee_price_minor' => 2500,
        ]);
        $this->availability($organization);

        $booking = $this->book(
            $type,
            CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc(),
            1,
            'paid@example.test',
        );

        $this->assertSame('pending_payment', $booking->status->value);
        $this->assertSame('reserved', $booking->tickets->first()->status->value);

        CarbonImmutable::setTestNow($booking->expires_at_utc->addMinute());
        $this->artisan('appointments:expire-pending-bookings')->assertSuccessful();
        $this->assertSame('pending_payment', $booking->fresh()->status->value);
        $this->assertSame('reserved', $booking->tickets->first()->fresh()->status->value);

        $payment = PaymentTransaction::create([
            'organization_id' => $booking->organization_id,
            'booking_id' => $booking->getKey(),
            'provider' => 'stripe',
            'purpose' => 'initial',
            'status' => 'pending',
            'amount_minor' => 2500,
            'currency' => 'CAD',
            'idempotency_key' => (string) Str::uuid(),
            'return_token_hash' => hash('sha256', Str::random(64), true),
            'provider_external_id' => 'cs_ticket_payment',
            'expires_at_utc' => now('UTC')->addHour(),
        ]);
        app(PaymentStateService::class)->complete($payment, 'pi_ticket_payment', 2500, 'CAD', []);

        $this->assertSame('confirmed', $booking->fresh()->status->value);
        $this->assertSame('issued', $booking->tickets->first()->fresh()->status->value);
    }

    public function test_held_section_fees_are_included_in_booking_price_and_ticket_snapshots(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-24 12:00 UTC'));
        [, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization, [
            'capacity' => 4,
            'ticket_seating_scheme' => 'section_seat',
            'ticket_seat_blocks' => [
                ['section' => 'Floor', 'row' => null, 'first_seat' => 1, 'last_seat' => 2, 'quantity' => 2, 'seat_fee_minor' => 500],
                ['section' => 'Balcony', 'row' => null, 'first_seat' => 1, 'last_seat' => 2, 'quantity' => 2, 'seat_fee_minor' => 0],
            ],
            'pricing_mode' => 'per_attendee',
            'attendee_pricing_mode' => 'flat',
            'attendee_price_minor' => 2000,
        ]);
        $this->availability($organization);
        $start = CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc();

        $floor = $this->book($type, $start, 2, 'floor@example.test');
        $this->assertSame(5000, $floor->base_price_minor);
        $this->assertSame(5000, $floor->price_minor);
        $this->assertSame([500, 500], $floor->tickets->pluck('seat_fee_minor')->all());
        $this->assertSame(['Floor', 'Floor'], $floor->tickets->pluck('section_label')->all());
        $this->assertSame(1000, (int) $floor->priceLines()->where('source_type', 'ticket_seating')->sum('amount_minor'));

        $balcony = $this->book($type->fresh(['organization', 'resources']), $start, 1, 'balcony@example.test');
        $this->assertSame(2000, $balcony->base_price_minor);
        $this->assertSame([0], $balcony->tickets->pluck('seat_fee_minor')->all());
        $this->assertSame(['Balcony'], $balcony->tickets->pluck('section_label')->all());
    }

    public function test_expired_unverified_booking_voids_tickets_and_releases_seats(): void
    {
        Notification::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-24 12:00 UTC'));
        [, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization, [
            'capacity' => 2,
            'email_verification_mode' => 'before_confirmation',
        ]);
        $this->availability($organization);
        $booking = $this->book(
            $type,
            CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc(),
            1,
            'unverified@example.test',
        );
        $this->assertSame('pending_email_verification', $booking->status->value);
        $this->assertSame('reserved', $booking->tickets->first()->status->value);

        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addHours(25));
        $this->artisan('appointments:expire-pending-bookings')->assertSuccessful();

        $ticket = $booking->tickets->first()->fresh();
        $this->assertSame('voided', $ticket->status->value);
        $this->assertNull($ticket->seat_key);
    }

    public function test_ticket_date_and_time_are_required_and_round_trip_in_organization_timezone(): void
    {
        [$user, $organization] = $this->ownerContext();
        $this->actingAs($user)->withSession(['active_organization_uuid' => $organization->uuid]);
        $this->post(route('appointment-types.store'), $this->configuration(['event_date' => '', 'event_time' => '']))
            ->assertSessionHasErrors(['event_date', 'event_time']);
        $this->post(route('appointment-types.store'), $this->configuration([
            'event_date' => '2027-10-31', 'event_time' => '18:37',
            'booking_notice_value' => 900, 'maximum_booking_notice_value' => 1,
            'seasonal_availability_enabled' => '1', 'season_start_date' => 'bad',
            'payment_collection_mode' => 'retainer', 'retainer_percentage' => 'bad',
        ]))->assertSessionHasNoErrors();
        $type = AppointmentType::where('name', 'Ticketed Concert')->firstOrFail();
        $event = $type->currentEventOccurrence();
        $this->assertSame('2027-10-31 22:37', $event->starts_at_utc->format('Y-m-d H:i'));
        $this->assertSame('America/Toronto', $event->timezone);
        $this->assertFalse($type->seasonal_availability_enabled);
        $this->assertSame(0, $type->booking_notice_value);
        $this->assertSame(0, $type->maximum_booking_notice_value);
        $this->assertSame('full', $type->payment_collection_mode->value);
        $this->get(route('appointment-types.edit', $type))->assertOk()->assertSee('2027-10-31')->assertSee('18:37');
        $this->put(route('appointment-types.update', $type), $this->configuration([
            'event_date' => '2027-11-01', 'event_time' => '19:00', 'event_location' => 'Concert Hall',
        ]))->assertSessionHasNoErrors();
        $this->assertSame(1, $type->eventOccurrences()->count());
        $this->assertSame('Concert Hall', $type->currentEventOccurrence()->venue);
    }

    public function test_fixed_event_ignores_notice_and_season_but_rejects_other_times(): void
    {
        CarbonImmutable::setTestNow('2026-08-24 12:00 UTC');
        [, $organization] = $this->ownerContext();
        $this->availability($organization);
        $type = $this->ticketType($organization, [
            'duration_value' => 60, 'show_start_offset_minutes' => 0, 'show_end_offset_minutes' => 60,
            'booking_notice_value' => 900, 'maximum_booking_notice_value' => 1,
            'seasonal_availability_enabled' => true, 'season_start_date' => '2025-01-01',
            'season_end_date' => '2025-01-02', 'season_recurrence' => 'once',
        ]);
        $start = CarbonImmutable::parse('2026-08-31 09:07', 'America/Toronto')->utc();
        $type->eventOccurrences()->update(['starts_at_utc' => $start]);
        $slots = app(\App\Domain\Bookings\PublicBookingAvailabilityService::class)->slots(
            $type, $start->startOfDay(), $start->startOfDay()->addDay(), 60, 'Asia/Tokyo', 1,
        );
        $this->assertCount(1, $slots);
        $this->assertTrue($slots[0]->startsAtUtc->equalTo($start));
        $this->assertFalse(app(\App\Domain\Availability\AvailabilityService::class)->isAvailableAt($type, $start->addDay(), 60));
        $this->expectException(\RuntimeException::class);
        app(PublicBookingHoldService::class)->acquire($type, $start->addMinutes(15), 60, 'America/Toronto', 1);
    }

    public function test_event_date_cannot_change_with_an_active_hold(): void
    {
        CarbonImmutable::setTestNow('2026-08-24 12:00 UTC');
        [$user, $organization] = $this->ownerContext();
        $this->availability($organization);
        $type = $this->ticketType($organization);
        app(PublicBookingHoldService::class)->acquire($type,
            CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc(), 180, 'America/Toronto', 1);
        $this->actingAs($user)->withSession(['active_organization_uuid' => $organization->uuid])
            ->put(route('appointment-types.update', $type), $this->configuration([
                'event_date' => '2026-09-07', 'capacity' => 5, 'duration_value' => 180,
                'show_end_offset_minutes' => 120,
            ]))->assertSessionHasErrors('event_date');
        $this->assertSame('2026-08-31', $type->currentEventOccurrence()->starts_at_utc->format('Y-m-d'));
    }

    public function test_unscheduled_ticket_type_has_no_slots(): void
    {
        [, $organization] = $this->ownerContext();
        $this->availability($organization);
        $type = $this->ticketType($organization);
        $type->eventOccurrences()->delete();
        $start = CarbonImmutable::parse('2026-08-31 00:00', 'America/Toronto')->utc();
        $this->assertSame([], app(\App\Domain\Availability\AvailabilityService::class)->slots($type, $start, $start->addDay()));
    }

    public function test_daylight_saving_missing_time_is_rejected(): void
    {
        [$user, $organization] = $this->ownerContext();
        $this->actingAs($user)->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('appointment-types.store'), $this->configuration([
                'event_date' => '2027-03-14', 'event_time' => '02:30',
            ]))->assertSessionHasErrors('event_time');
    }

    public function test_free_hold_hides_price_and_coupon_unless_questions_or_applicable_fees_can_charge(): void
    {
        CarbonImmutable::setTestNow('2026-08-24 12:00 UTC');
        [, $organization] = $this->ownerContext();
        $this->availability($organization);
        $type = $this->ticketType($organization);
        $lease = app(PublicBookingHoldService::class)->acquire($type,
            CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc(), 180, 'America/Toronto', 1);
        $url = route('public.booking-holds.edit', $lease->token);
        $quoteUrl = route('public.booking-holds.quote', $lease->token);
        $this->get($url)->assertOk()->assertViewHas('showPricing', false);
        $this->postJson($quoteUrl, [])->assertOk()->assertJsonPath('show_pricing', false);
        $question = $type->questions()->create([
            'type' => 'number', 'label' => 'Extras', 'is_required' => false, 'is_active' => true,
            'pricing_adjustment_type' => 'fixed', 'pricing_amount_minor' => 500,
            'pricing_application_mode' => 'per_unit',
        ]);
        $this->get($url)->assertOk()->assertViewHas('showPricing', true);
        $this->postJson($quoteUrl, ['answers' => [$question->uuid => '2']])
            ->assertOk()->assertJsonPath('show_pricing', true)->assertJsonPath('total_minor', 1000);
        $question->update(['is_active' => false]);
        $rule = $type->shortNoticeFeeRules()->create([
            'threshold_value' => 1, 'threshold_unit' => 'hour', 'adjustment_type' => 'fixed',
            'fixed_amount_minor' => 250, 'is_active' => true, 'position' => 1,
        ]);
        $this->get($url)->assertOk()->assertViewHas('showPricing', false);
        $this->postJson($quoteUrl, [])->assertOk()->assertJsonPath('show_pricing', false);
        $rule->update(['threshold_value' => 10, 'threshold_unit' => 'day']);
        $this->get($url)->assertOk()->assertViewHas('showPricing', true);
        $this->postJson($quoteUrl, [])->assertOk()->assertJsonPath('show_pricing', true)->assertJsonPath('total_minor', 250);
    }

    public function test_public_slot_response_batches_event_lookups_and_keeps_show_labels_and_prices(): void
    {
        CarbonImmutable::setTestNow('2026-08-24 12:00:00 UTC');
        [, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization, [
            'pricing_mode' => 'per_attendee', 'attendee_pricing_mode' => 'flat', 'attendee_price_minor' => 2500,
        ]);
        $start = CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc();
        $slots = [];
        for ($i = 0; $i < 12; $i++) {
            $time = $start->addMinutes($i * 15);
            if ($i > 0) {
                $type->eventOccurrences()->create(['starts_at_utc' => $time, 'timezone' => 'America/Toronto', 'is_active' => true]);
            }
            $slots[] = new BookableSlot($time, $time->addHours(3), null, 5);
        }
        $this->mock(PublicBookingAvailabilityService::class)->shouldReceive('slots')->once()->andReturn($slots);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'from `event_occurrences`')) { $queries[] = $query->sql; }
        });

        $this->getJson(route('public.booking.slots', [$type, 'access_mode' => 'direct', 'timezone' => 'America/Toronto',
            'date' => '2026-08-31', 'attendee_count' => 2]))->assertOk()
            ->assertJsonCount(12, 'slots')->assertJsonPath('slots.0.price_minor', 5000)
            ->assertJsonPath('slots.0.client_event_label', 'Doors 9:00 AM · Show 10:00 AM – 11:00 AM')
            ->assertJsonPath('slots.11.client_event_label', 'Doors 11:45 AM · Show 12:45 PM – 1:45 PM');
        $this->assertCount(1, $queries);
    }

    public function test_event_batch_is_scoped_to_the_type_and_booking_reads_ignore_stale_occurrences(): void
    {
        [, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization);
        $other = $this->ticketType(Organization::factory()->create());
        $type->eventOccurrences()->update(['venue' => 'Own venue']);
        $other->eventOccurrences()->update(['venue' => 'Other venue']);
        $occurrence = $type->eventOccurrences()->firstOrFail();
        $start = CarbonImmutable::instance($occurrence->starts_at_utc);
        $slots = [new BookableSlot($start, $start->addHours(3), null, 5)];
        $events = app(TicketEventService::class);
        $this->assertSame('Own venue', $events->attributesForSlots($type, $slots)[0]['event_location']);

        $type->load('eventOccurrences');
        $occurrence->update(['venue' => 'Changed venue']);
        $this->assertSame('Changed venue', $events->attributesForSlots($type, $slots)[0]['event_location']);
        $this->assertSame('Changed venue', $events->appointmentAttributes($type, $start, $start->addHours(3))['event_location']);
        $occurrence->update(['is_active' => false]);
        foreach (['batch', 'booking'] as $mode) {
            try {
                $mode === 'batch' ? $events->attributesForSlots($type, $slots) : $events->appointmentAttributes($type, $start, $start->addHours(3));
                $this->fail('Inactive occurrences must be rejected even when a stale relation is loaded.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Please select the configured event date and time.', $exception->getMessage());
            }
        }
    }

    public function test_event_batch_preserves_validation_of_show_times_and_event_modes(): void
    {
        [, $organization] = $this->ownerContext();
        $type = $this->ticketType($organization);
        $start = CarbonImmutable::instance($type->eventOccurrences()->firstOrFail()->starts_at_utc);
        $slots = [new BookableSlot($start, $start->addHours(3), null, 5)];
        foreach ([['show_start_offset_minutes' => 200], ['show_end_offset_minutes' => 10], ['attendance_mode' => 'single'], ['duration_mode' => 'variable'], ['pricing_mode' => 'fixed']] as $invalid) {
            try {
                app(TicketEventService::class)->attributesForSlots($type->fresh()->fill($invalid), $slots);
                $this->fail('Invalid event configuration must be rejected.');
            } catch (\RuntimeException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
        $this->assertSame([], app(TicketEventService::class)->attributesForSlots($type, []));
    }

    private function configuration(array $overrides = []): array
    {
        return array_replace([
            'event_date' => '2026-08-31', 'event_time' => '09:00',
            'name' => 'Ticketed Concert',
            'visibility' => 'public',
            'attendance_mode' => 'group',
            'capacity' => 10,
            'ticketing_enabled' => '1',
            'show_start_offset_minutes' => 60,
            'show_end_offset_minutes' => 180,
            'ticket_seating_scheme' => 'consecutive',
            'duration_mode' => 'fixed',
            'duration_unit' => 'minute',
            'duration_value' => 240,
            'start_interval_minutes' => 60,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
            'pricing_mode' => 'free',
            'email_verification_mode' => 'none',
            'is_active' => '1',
        ], $overrides);
    }

    private function ticketType(Organization $organization, array $overrides = []): AppointmentType
    {
        $type = AppointmentType::create(array_replace([
            'organization_id' => $organization->getKey(),
            'name' => 'Live Concert', 'slug' => 'live-concert', 'visibility' => 'public',
            'attendance_mode' => 'group', 'capacity' => 5,
            'ticketing_enabled' => true, 'show_start_offset_minutes' => 60, 'show_end_offset_minutes' => 120,
            'ticket_seating_scheme' => 'consecutive', 'ticket_seat_optional' => false, 'ticket_seat_blocks' => [],
            'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 180,
            'start_interval_minutes' => 180, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
            'pricing_mode' => 'free', 'email_verification_mode' => 'none', 'is_active' => true,
        ], $overrides));
        $type->eventOccurrences()->create([
            'starts_at_utc' => CarbonImmutable::parse('2026-08-31 09:00', 'America/Toronto')->utc(),
            'timezone' => 'America/Toronto', 'venue' => $type->event_location, 'is_active' => true,
        ]);
        return $type;
    }

    private function availability(Organization $organization): void
    {
        app(AvailabilityScheduleService::class)->save(
            $organization,
            AvailabilityScope::Organization,
            $organization,
            'America/Toronto',
            true,
            [['weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00']],
        );
    }

    private function book(AppointmentType $type, CarbonImmutable $start, int $count, string $email)
    {
        $lease = app(PublicBookingHoldService::class)->acquire(
            $type->fresh(['organization', 'resources']),
            $start,
            180,
            'America/Toronto',
            $count,
        );
        $result = app(BookingCreationService::class)->createFromHold(
            $lease->token,
            ['first_name' => 'Ticket', 'last_name' => 'Buyer', 'email' => $email],
            array_fill(0, max(0, $count - 1), ['first_name' => 'Guest']),
        );

        return $result->booking->fresh(['appointment', 'tickets']);
    }

    private function ownerContext(): array
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->create(['timezone' => 'America/Toronto', 'currency' => 'CAD']);
        OrganizationMembership::create([
            'organization_id' => $organization->getKey(),
            'person_id' => $user->person_id,
            'role' => MembershipRole::Owner,
            'status' => MembershipStatus::Active,
        ]);

        return [$user, $organization];
    }
}
