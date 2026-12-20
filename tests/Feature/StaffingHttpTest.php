<?php

namespace Tests\Feature;

use App\Domain\Availability\AvailabilityScheduleService;
use App\Domain\Staffing\StaffingService;
use App\Enums\AvailabilityScope;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Jobs\ProcessStaffingRequest;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Booking;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\OrganizationMembership;
use App\Models\Resource;
use App\Models\ResourceGroup;
use App\Models\StaffingInvitation;
use App\Models\StaffingRequest;
use App\Models\User;
use App\Notifications\StaffingInvitationEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class StaffingHttpTest extends TestCase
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

    public function test_owner_can_add_a_booking_specific_group_invite_pause_and_withdraw(): void
    {
        $c = $this->context(mode: 'automatic');
        $this->signIn($c['owner'], $c['organization']);
        $this->get(route('bookings.show', $c['booking']))->assertOk()->assertSee('Manage on-demand staffing');
        $screen = route('bookings.staffing.show', $c['booking']);
        $this->get($screen)->assertOk()->assertSee('No on-demand staffing groups have been added');
        $this->from($screen)->post(route('bookings.staffing.store', $c['booking']), [
            'group_uuid' => $c['group']->uuid, 'minimum_staff' => 0, 'desired_staff' => 1,
        ])->assertRedirect($screen)->assertSessionHasNoErrors();
        $request = StaffingRequest::sole();
        $this->assertSame('action_required', $request->status);
        $this->assertNotNull($request->activated_at_utc);
        $this->assertSame(0, $c['type']->resources()->count());
        $this->assertNull($c['appointment']->fresh()->staffing_snapshotted_at_utc);
        $this->get($screen)->assertOk()->assertSee('Invite another group member')->assertSee('Help3');

        $this->from($screen)->post(route('bookings.staffing.invite', [$c['booking'], $request]), [
            'resource_uuid' => $c['resource']->uuid,
        ])->assertRedirect($screen)->assertSessionHasNoErrors();
        $invitation = StaffingInvitation::sole();
        $this->assertSame('pending', $invitation->status);
        $this->assertSame($c['owner']->person_id, $invitation->invited_by_person_id);
        $this->assertSame(0, $c['appointment']->resources()->count());
        Notification::assertSentOnDemand(StaffingInvitationEmail::class);

        $this->post(route('bookings.staffing.pause', [$c['booking'], $request]), ['paused' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($request->fresh()->automatic_paused);
        $this->get($screen)->assertOk()->assertSee('Resume automatic invitations')->assertSee('Pending');
        $this->post(route('bookings.staffing.withdraw', [$c['booking'], $invitation]))->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $invitation->fresh()->status);
        $this->assertSame(0, $c['appointment']->resources()->count());
        $this->get($screen)->assertOk()->assertSee('Withdrawn');
    }

    public function test_employee_cannot_manage_staffing_or_see_a_booking_merely_by_being_invited(): void
    {
        $c = $this->context();
        $request = $this->open($c);
        $this->signIn($c['helper'], $c['organization']);
        $this->get(route('bookings.staffing.show', $c['booking']))->assertForbidden();
        $this->post(route('bookings.staffing.store', $c['booking']), ['group_uuid' => $c['group']->uuid, 'minimum_staff' => 0, 'desired_staff' => 1])->assertForbidden();
        $this->post(route('bookings.staffing.invite', [$c['booking'], $request]), ['resource_uuid' => $c['resource']->uuid])->assertForbidden();
        $this->post(route('bookings.staffing.pause', [$c['booking'], $request]), ['paused' => true])->assertForbidden();
        $this->assertSame(0, $request->invitations()->count());

        $invitation = app(StaffingService::class)->invite($request, $c['resource']);
        $this->get(route('bookings.show', $c['booking']))->assertForbidden();
        $this->post(route('bookings.staffing.withdraw', [$c['booking'], $invitation]))->assertForbidden();
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame(0, $c['appointment']->resources()->count());
    }

    public function test_booking_request_and_invitation_routes_reject_cross_organization_or_cross_appointment_ids(): void
    {
        $first = $this->context();
        $foreign = $this->context();
        $firstRequest = $this->open($first);
        $foreignRequest = $this->open($foreign);
        $foreignInvitation = app(StaffingService::class)->invite($foreignRequest, $foreign['resource']);
        $otherBooking = $this->anotherBooking($first);
        $this->signIn($first['owner'], $first['organization']);
        $this->get(route('bookings.staffing.show', $foreign['booking']))->assertNotFound();
        $this->post(route('bookings.staffing.store', $first['booking']), ['group_uuid' => $foreign['group']->uuid, 'minimum_staff' => 0, 'desired_staff' => 1])->assertNotFound();
        $this->post(route('bookings.staffing.invite', [$first['booking'], $foreignRequest]), ['resource_uuid' => $foreign['resource']->uuid])->assertNotFound();
        $this->post(route('bookings.staffing.withdraw', [$first['booking'], $foreignInvitation]))->assertNotFound();
        $this->post(route('bookings.staffing.pause', [$otherBooking, $firstRequest]), ['paused' => 1])->assertNotFound();
        $this->post(route('bookings.staffing.invite', [$otherBooking, $firstRequest]), ['resource_uuid' => $first['resource']->uuid])->assertNotFound();
        $firstInvitation = app(StaffingService::class)->invite($firstRequest, $first['resource']);
        $this->post(route('bookings.staffing.withdraw', [$otherBooking, $firstInvitation]))->assertNotFound();
        $this->assertSame('pending', $firstInvitation->fresh()->status);
        $this->assertSame('pending', $foreignInvitation->fresh()->status);
    }

    public function test_public_invitation_shows_work_details_without_customer_or_questionnaire_data(): void
    {
        $c = $this->context();
        config(['analytics.google_measurement_id' => 'G-STAFFTEST1']);
        $c['organization']->update(['google_analytics_measurement_id' => 'G-STAFFORG1']);
        $c['appointment']->update(['default_address_snapshot' => '123 Studio Street, Cornwall, Ontario']);
        $c['booking']->answers()->create([
            'question_uuid_snapshot' => (string) Str::uuid(), 'question_label' => 'Private family instructions',
            'question_type' => 'textarea', 'value_json' => ['value' => 'Sensitive customer note'],
            'normalized_json' => ['value' => 'Sensitive customer note'], 'position' => 1,
        ]);
        [$invitation, $token] = $this->offer($c);
        Auth::logout();
        $this->get(route('public.staffing-invitations.show', [$invitation, $token]))->assertOk()
            ->assertSee('Can you help?')->assertSee('Help3')->assertSee('123 Studio Street, Cornwall, Ontario')
            ->assertSee('Accept invitation')->assertSee('I cannot attend')->assertSee('Reply by:')
            ->assertDontSee('private-client@example.test')->assertDontSee('Private family instructions')
            ->assertDontSee('Sensitive customer note')->assertDontSee($c['booking']->reference)
            ->assertDontSee('googletagmanager.com')->assertDontSee('G-STAFFTEST1')->assertDontSee('G-STAFFORG1')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertSame('pending', $invitation->fresh()->status, 'Viewing the page does not accept or reserve the person.');
        $this->assertSame(0, $c['appointment']->resources()->count());
    }

    public function test_public_acceptance_assigns_only_that_appointment_and_replay_is_rejected(): void
    {
        $c = $this->context();
        config(['analytics.google_measurement_id' => 'G-STAFFTEST1']);
        [$invitation, $token] = $this->offer($c, minimum: 1);
        Auth::logout();
        $this->assertSame('pending_staff_confirmation', $c['booking']->fresh()->status->value);
        $this->post(route('public.staffing-invitations.respond', [$invitation, $token]), ['action' => 'accepted', 'response_note' => 'Available.'])
            ->assertOk()->assertSee('You are assigned')->assertDontSee('googletagmanager.com')->assertDontSee('G-STAFFTEST1');
        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->assertSame('Available.', $invitation->fresh()->response_note);
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
        $this->assertTrue($c['appointment']->resources()->whereKey($c['resource']->getKey())->exists());
        $this->assertFalse($c['type']->resources()->whereKey($c['resource']->getKey())->exists());
        $this->post(route('public.staffing-invitations.respond', [$invitation, $token]), ['action' => 'declined'])->assertNotFound();
        $this->get(route('public.staffing-invitations.show', [$invitation, $token]))->assertNotFound();
        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->assertSame(1, $c['appointment']->resources()->count());
    }

    public function test_public_decline_records_the_response_without_cancelling_the_booking(): void
    {
        $c = $this->context();
        [$invitation, $token] = $this->offer($c);
        Auth::logout();
        $this->post(route('public.staffing-invitations.respond', [$invitation, $token]), ['action' => 'declined', 'response_note' => 'Working elsewhere.'])
            ->assertOk()->assertSee('Response recorded');
        $this->assertSame('declined', $invitation->fresh()->status);
        $this->assertSame('Working elsewhere.', $invitation->fresh()->response_note);
        $this->assertSame('confirmed', $c['booking']->fresh()->status->value);
        $this->assertSame('scheduled', $c['appointment']->fresh()->status->value);
        $this->assertSame(0, $c['appointment']->resources()->count());
    }

    public function test_wrong_token_expired_invitation_and_invalid_response_cannot_assign_staff(): void
    {
        $c = $this->context();
        [$invitation, $token] = $this->offer($c);
        Auth::logout();
        $this->get(route('public.staffing-invitations.show', [$invitation, 'wrong-token']))->assertNotFound();
        $this->post(route('public.staffing-invitations.respond', [$invitation, 'wrong-token']), ['action' => 'accepted'])->assertNotFound();
        $url = route('public.staffing-invitations.respond', [$invitation, $token]);
        $this->from($url)->post($url, ['action' => 'not-needed'])->assertSessionHasErrors('action');
        $this->assertSame('pending', $invitation->fresh()->status);
        $invitation->update(['expires_at_utc' => now('UTC')->subSecond()]);
        $this->get(route('public.staffing-invitations.show', [$invitation, $token]))->assertStatus(410);
        $this->from($url)->post($url, ['action' => 'accepted'])->assertSessionHasErrors('invitation');
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame(0, $c['appointment']->resources()->count());
    }

    public function test_token_from_another_invitation_cannot_be_reused_with_a_different_uuid(): void
    {
        $first = $this->context();
        $second = $this->context();
        [$invitation, $token] = $this->offer($first);
        [$otherInvitation] = $this->offer($second);
        Auth::logout();
        $this->get(route('public.staffing-invitations.show', [$otherInvitation, $token]))->assertNotFound();
        $this->post(route('public.staffing-invitations.respond', [$otherInvitation, $token]), ['action' => 'accepted'])->assertNotFound();
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame('pending', $otherInvitation->fresh()->status);
    }

    public function test_new_screens_render_forms_and_links_through_the_shared_responsive_layouts(): void
    {
        $c = $this->context();
        $request = $this->open($c);
        $this->signIn($c['owner'], $c['organization']);
        foreach ([
            route('resource-groups.index'), route('resource-groups.edit', $c['group']),
            route('appointment-types.staffing.edit', $c['type']), route('bookings.staffing.show', $c['booking']),
        ] as $url) {
            $response = $this->get($url)->assertOk();
            $response->assertSee('name="viewport"', false);
            $this->assertStringNotContainsString('@csrf', $response->getContent());
            $this->assertStringNotContainsString('@endif', $response->getContent());
        }
        $this->get(route('bookings.staffing.show', $c['booking']))->assertSee(route('bookings.staffing.invite', [$c['booking'], $request]), false);
        $this->get(route('appointment-types.staffing.edit', $c['type']))->assertSee(route('appointment-types.staffing.store', $c['type']), false);
    }

    private function open(array $c, int $minimum = 0): StaffingRequest
    {
        return app(StaffingService::class)->openForAppointment($c['appointment'], $c['group'], $minimum, 1);
    }

    private function offer(array $c, int $minimum = 0): array
    {
        $invitation = app(StaffingService::class)->invite($this->open($c, $minimum), $c['resource']);
        $token = null;
        Notification::assertSentOnDemand(StaffingInvitationEmail::class, function (StaffingInvitationEmail $notification) use ($invitation, &$token): bool {
            if (! $notification->invitation->is($invitation)) {
                return false;
            }
            $token = $notification->token;
            return true;
        });
        return [$invitation, $token];
    }

    private function signIn(User $user, Organization $organization): void
    {
        $this->actingAs($user)->withSession(['active_organization_uuid' => $organization->uuid]);
    }

    private function context(string $mode = 'manual'): array
    {
        $owner = User::factory()->create();
        $helper = User::factory()->create();
        $organization = Organization::factory()->create(['currency' => 'CAD', 'timezone' => 'UTC']);
        foreach ([[$owner, MembershipRole::Owner], [$helper, MembershipRole::Employee]] as [$user, $role]) {
            OrganizationMembership::create(['organization_id' => $organization->getKey(), 'person_id' => $user->person_id, 'role' => $role, 'status' => MembershipStatus::Active]);
        }
        app(AvailabilityScheduleService::class)->save($organization, AvailabilityScope::Organization, $organization, 'UTC', true,
            array_map(fn (int $day) => ['weekday' => $day, 'start_time' => '00:00', 'end_time' => '23:59'], range(0, 6)));
        $type = $organization->appointmentTypes()->create([
            'name' => 'Photo session', 'slug' => 'photo-session', 'visibility' => 'public', 'attendance_mode' => 'single', 'capacity' => 1,
            'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60, 'start_interval_minutes' => 60,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'pricing_mode' => 'free',
            'email_verification_mode' => 'none', 'requires_resource_confirmation' => false, 'is_active' => true,
        ]);
        $start = CarbonImmutable::now('UTC')->addDays(2)->setTime(14, 0);
        $appointment = $type->appointments()->create([
            'organization_id' => $organization->getKey(), 'starts_at_utc' => $start, 'ends_at_utc' => $start->addHour(),
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->addHour(),
            'scheduling_timezone' => 'UTC', 'duration_value' => 60, 'capacity' => 1, 'status' => 'scheduled',
        ]);
        $contact = OrganizationContact::create(['organization_id' => $organization->getKey(), 'first_name' => 'Private', 'last_name' => 'Client', 'email' => 'private-client@example.test']);
        $booking = Booking::create([
            'organization_id' => $organization->getKey(), 'appointment_id' => $appointment->getKey(), 'appointment_type_id' => $type->getKey(),
            'organization_contact_id' => $contact->getKey(), 'reference' => strtoupper(Str::random(12)), 'status' => 'confirmed',
            'attendee_count' => 1, 'booking_timezone' => 'UTC', 'base_price_minor' => 0, 'price_minor' => 0, 'currency' => 'CAD',
            'first_name' => 'Private', 'last_name' => 'Client', 'email' => 'private-client@example.test', 'email_normalized' => 'private-client@example.test',
            'manage_token_hash' => random_bytes(32), 'requires_resource_confirmation' => false,
        ]);
        $resource = Resource::create(['organization_id' => $organization->getKey(), 'person_id' => $helper->person_id, 'type' => 'person', 'name' => 'Help3', 'is_active' => true, 'is_required_by_default' => false]);
        $group = ResourceGroup::create(['organization_id' => $organization->getKey(), 'name' => 'Help', 'escalation_mode' => $mode]);
        $group->members()->attach($resource);
        return compact('owner', 'helper', 'organization', 'type', 'appointment', 'booking', 'resource', 'group');
    }

    private function anotherBooking(array $context): Booking
    {
        $appointment = $context['appointment']->replicate();
        $appointment->starts_at_utc = $appointment->starts_at_utc->addDay();
        $appointment->ends_at_utc = $appointment->ends_at_utc->addDay();
        $appointment->blocked_starts_at_utc = $appointment->blocked_starts_at_utc->addDay();
        $appointment->blocked_ends_at_utc = $appointment->blocked_ends_at_utc->addDay();
        $appointment->save();
        $booking = $context['booking']->replicate();
        $booking->appointment_id = $appointment->getKey();
        $booking->reference = strtoupper(Str::random(12));
        $booking->save();
        return $booking;
    }
}
