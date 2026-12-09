<?php

namespace Tests\Feature;

use App\Domain\Appointments\AppointmentLocationService;
use App\Domain\Calendars\CalendarSyncService;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Booking;
use App\Models\CalendarConnection;
use App\Models\ExternalCalendar;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Resource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AppointmentCalendarLocationTest extends TestCase
{
    use RefreshDatabase;

    private const STUDIO = '123 Studio Street, Ottawa, ON K1A 0A1, Canada';
    private const CLIENT = '456 Client Street, Cornwall, ON K6H 1A1, Canada';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([
            'https://www.googleapis.com/calendar/v3/calendars/*' => Http::response(['id' => 'google-event']),
            'https://graph.microsoft.com/v1.0/me/calendars/*' => Http::response(['id' => 'microsoft-event']),
        ]);
    }

    public function test_default_address_is_written_in_both_providers_location_fields_on_create(): void
    {
        $appointment = $this->appointment();
        $this->setDefault($appointment->appointmentType);
        $this->booking($appointment);

        $this->sync($appointment);
        $this->assertProviderLocations('POST', self::STUDIO);
        $this->assertDatabaseCount('appointment_external_events', 2);

        $this->sync($appointment);
        Http::assertSentCount(2);
    }

    public function test_reconciliation_updates_existing_calendar_events_without_creating_duplicates(): void
    {
        $appointment = $this->appointment();
        $this->booking($appointment);

        $this->sync($appointment);
        $this->assertProviderLocations('POST', '');
        $this->setDefault($appointment->appointmentType);

        $this->sync($appointment);
        $this->assertProviderLocations('PATCH', self::STUDIO);
        $this->assertDatabaseCount('appointment_external_events', 2);
        Http::assertSentCount(4);

        $this->sync($appointment);
        Http::assertSentCount(4);
    }

    public function test_first_address_field_in_booking_order_overrides_default_and_second_address(): void
    {
        $appointment = $this->appointment();
        $this->setDefault($appointment->appointmentType);
        $booking = $this->booking($appointment);

        // Save the second address first to ensure database insertion order is irrelevant.
        $this->addressAnswer($booking, 9, 'Billing street', 'Billing address');
        $first = $this->addressAnswer($booking, 2, '456 client st', self::CLIENT);
        $this->sync($appointment);
        $this->assertProviderLocations('POST', self::CLIENT);

        // The first applicable address is optional; do not use the billing address
        // when it was left blank.
        $first->update(['value_json' => null, 'normalized_json' => null]);
        $this->sync($appointment);
        $this->assertProviderLocations('PATCH', self::STUDIO);

        // Older imported answers may only have their raw string value.
        $first->update(['value_json' => ['value' => '789 Old Road, Ottawa, Canada']]);
        $this->sync($appointment);
        $this->assertProviderLocations('PATCH', '789 Old Road, Ottawa, Canada');
        $this->assertDatabaseCount('appointment_external_events', 2);
    }

    public function test_hidden_address_question_without_answer_uses_default(): void
    {
        $appointment = $this->appointment();
        $type = $appointment->appointmentType;
        $this->setDefault($type);
        $type->questions()->create([
            'type' => 'address', 'label' => 'On-location address',
            'is_required' => false, 'is_active' => true, 'position' => 1,
        ]);
        // A conditionally hidden question is not persisted in booking_answers.
        $this->booking($appointment);
        $this->sync($appointment);
        $this->assertProviderLocations('POST', self::STUDIO);
    }

    public function test_shared_slot_never_uses_an_arbitrary_customer_address(): void
    {
        $appointment = $this->appointment();
        $this->setDefault($appointment->appointmentType);
        $first = $this->booking($appointment);
        $second = $this->booking($appointment);
        $this->addressAnswer($first, 1, self::CLIENT, self::CLIENT);
        $this->addressAnswer($second, 1, 'Different address', 'Different address');

        $this->sync($appointment);
        $this->assertProviderLocations('POST', '');
        $second->update(['status' => 'cancelled']);
        $this->sync($appointment);
        $this->assertProviderLocations('PATCH', self::CLIENT);
    }

    public function test_online_meeting_never_uses_physical_address(): void
    {
        $appointment = $this->appointment();
        $this->setDefault($appointment->appointmentType);
        $booking = $this->booking($appointment);
        $this->addressAnswer($booking, 1, self::CLIENT, self::CLIENT);
        $appointment->appointmentType->update(['is_online' => true, 'meeting_provider' => 'jitsi']);
        $appointment->update(['meeting_provider' => 'jitsi', 'meeting_status' => 'pending']);
        $this->sync($appointment);
        $this->assertProviderLocations('POST', '');

        $url = 'https://meet.jit.si/private-example';
        $appointment->update(['meeting_status' => 'ready', 'meeting_join_url' => $url]);
        $this->sync($appointment);
        $this->assertProviderLocations('PATCH', $url);
    }

    public function test_explicit_venue_and_booking_time_default_snapshot_are_preserved(): void
    {
        $appointment = $this->appointment();
        $address = $this->setDefault($appointment->appointmentType);
        $snapshot = app(AppointmentLocationService::class)->defaultSnapshot($appointment->appointmentType);
        $appointment->update(['default_address_snapshot' => $snapshot]);
        $booking = $this->booking($appointment);
        $address->update(['formatted_address' => 'New studio, Ottawa, Canada']);

        $this->sync($appointment);
        $this->assertProviderLocations('POST', self::STUDIO);

        $address->delete();
        $this->sync($appointment);
        Http::assertSentCount(2);

        $this->addressAnswer($booking, 1, self::CLIENT, self::CLIENT);
        $appointment->update(['event_location' => 'Explicit event venue']);
        $this->sync($appointment);
        $this->assertProviderLocations('PATCH', 'Explicit event venue');
    }

    public function test_new_appointment_without_default_does_not_acquire_later_configuration(): void
    {
        $appointment = $this->appointment();
        $appointment->update(['default_address_snapshot' => '']);
        $this->booking($appointment);
        $this->setDefault($appointment->appointmentType);
        $this->sync($appointment);
        $this->assertProviderLocations('POST', '');
    }

    private function sync(Appointment $appointment): void
    {
        app(CalendarSyncService::class)->syncAppointment($appointment->fresh());
    }

    private function assertProviderLocations(string $method, string $location): void
    {
        Http::assertSent(fn ($request) => $request->method() === $method
            && str_starts_with($request->url(), 'https://www.googleapis.com/calendar/v3/')
            && $request['location'] === $location);
        Http::assertSent(fn ($request) => $request->method() === $method
            && str_starts_with($request->url(), 'https://graph.microsoft.com/v1.0/')
            && $request['location'] === ['displayName' => $location]);
    }

    private function appointment(): Appointment
    {
        $organization = Organization::factory()->create();
        $type = $organization->appointmentTypes()->create([
            'name' => 'Photo session', 'slug' => 'photo-session', 'visibility' => 'public',
            'attendance_mode' => 'group', 'capacity' => 5,
            'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60,
            'pricing_mode' => 'free', 'is_active' => true,
        ]);
        $resource = Resource::create([
            'organization_id' => $organization->getKey(), 'type' => 'person', 'name' => 'Staff',
            'is_active' => true, 'is_required_by_default' => true,
        ]);
        $type->resources()->attach($resource->getKey(), ['is_required' => true, 'requirement_mode' => 'inherit']);
        foreach (['google', 'microsoft'] as $provider) {
            $connection = CalendarConnection::create([
                'organization_id' => $organization->getKey(), 'resource_id' => $resource->getKey(),
                'provider' => $provider, 'access_token' => 'token', 'refresh_token' => 'refresh',
                'token_expires_at_utc' => now('UTC')->addHour(), 'status' => 'active',
            ]);
            $id = $provider.'-calendar';
            $calendar = ExternalCalendar::create([
                'calendar_connection_id' => $connection->getKey(), 'external_id' => $id,
                'external_id_hash' => hash('sha256', $id, true), 'name' => $provider,
                'can_write' => true, 'is_active' => true,
            ]);
            $type->externalCalendars()->attach($calendar->getKey(), ['check_availability' => false, 'create_event' => true]);
        }

        $start = now('UTC')->addDay()->startOfHour();
        $appointment = Appointment::create([
            'organization_id' => $organization->getKey(), 'appointment_type_id' => $type->getKey(),
            'starts_at_utc' => $start, 'ends_at_utc' => $start->copy()->addHour(),
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->copy()->addHour(),
            'scheduling_timezone' => 'America/Toronto', 'duration_value' => 60,
            'capacity' => 5, 'status' => 'scheduled',
        ]);
        $appointment->resources()->attach($resource->getKey(), ['is_required' => true]);

        return $appointment;
    }

    private function setDefault(AppointmentType $type): \App\Models\OrganizationAddress
    {
        $address = $type->organization->addresses()->create([
            'label' => 'Studio', 'formatted_address' => self::STUDIO,
            'google_place_id' => 'studio-place', 'verified_at' => now(),
        ]);
        $type->update(['default_address_id' => $address->getKey()]);

        return $address;
    }

    private function booking(Appointment $appointment): Booking
    {
        $contact = OrganizationContact::factory()->create(['organization_id' => $appointment->organization_id]);

        return $appointment->bookings()->create([
            'organization_id' => $appointment->organization_id,
            'appointment_type_id' => $appointment->appointment_type_id,
            'organization_contact_id' => $contact->getKey(),
            'reference' => Str::upper(Str::random(12)), 'status' => 'confirmed', 'attendee_count' => 1,
            'booking_timezone' => 'America/Toronto', 'price_minor' => 0, 'currency' => 'CAD',
            'first_name' => 'Client', 'last_name' => 'Example', 'email' => 'client@example.test',
            'email_normalized' => 'client@example.test', 'manage_token_hash' => random_bytes(32),
        ]);
    }

    private function addressAnswer(Booking $booking, int $position, string $raw, string $formatted): \App\Models\BookingAnswer
    {
        return $booking->answers()->create([
            'question_uuid_snapshot' => (string) Str::uuid(), 'question_label' => 'Address '.$position,
            'question_type' => 'address', 'value_json' => ['value' => $raw],
            'normalized_json' => ['formatted_address' => $formatted], 'position' => $position,
        ]);
    }
}
