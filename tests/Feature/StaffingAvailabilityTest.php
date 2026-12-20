<?php

namespace Tests\Feature;

use App\Domain\Availability\AvailabilityInterval;
use App\Domain\Availability\AvailabilityScheduleService;
use App\Domain\Calendars\CalendarAvailabilityService;
use App\Domain\Calendars\CalendarManager;
use App\Domain\Calendars\CalendarSelectionService;
use App\Domain\Staffing\StaffingAvailabilityService;
use App\Enums\AvailabilityScope;
use App\Exceptions\StaffingUnavailableException;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\CalendarConnection;
use App\Models\ExternalCalendar;
use App\Models\Organization;
use App\Models\Resource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class StaffingAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-20 12:00 UTC');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_an_unassigned_resource_can_be_checked_without_adding_any_allocation(): void
    {
        $appointment = $this->appointment();
        $resource = $this->resource($appointment->organization);

        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
        $this->assertSame(0, $appointment->resources()->count());
        $this->assertSame(0, $appointment->appointmentType->resources()->count());
    }

    public function test_active_holds_block_but_expired_and_released_holds_do_not(): void
    {
        $appointment = $this->appointment();
        $resource = $this->resource($appointment->organization);
        $hold = $appointment->appointmentType->bookingHolds()->create([
            'organization_id' => $appointment->organization_id,
            'token_hash' => random_bytes(32),
            'starts_at_utc' => $appointment->starts_at_utc,
            'ends_at_utc' => $appointment->ends_at_utc,
            'blocked_starts_at_utc' => $appointment->blocked_starts_at_utc,
            'blocked_ends_at_utc' => $appointment->blocked_ends_at_utc,
            'booking_timezone' => 'UTC', 'duration_value' => 60, 'attendee_count' => 1,
            'status' => 'active', 'expires_at_utc' => now('UTC')->addMinute(),
        ]);
        $hold->resources()->attach($resource);
        $this->assertFalse($this->service()->isAvailable($resource, $appointment));
        $hold->update(['expires_at_utc' => now('UTC')]);
        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
        $hold->update(['expires_at_utc' => now('UTC')->addMinute(), 'status' => 'released']);
        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
    }

    public function test_appointments_in_another_organization_block_a_shared_person_resource(): void
    {
        $appointment = $this->appointment();
        $other = $this->appointment();
        $resource = $this->resource($other->organization);
        $resource->organizations()->attach($appointment->organization);
        $other->resources()->attach($resource);

        $this->assertFalse($this->service()->isAvailable($resource, $appointment));
        $other->update(['status' => 'cancelled']);
        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
    }

    public function test_a_different_resource_for_the_same_person_also_blocks_the_invitation(): void
    {
        $appointment = $this->appointment();
        $other = $this->appointment();
        $resource = $this->resource($appointment->organization);
        $alias = $this->resource($other->organization, $resource->person_id);
        $other->resources()->attach($alias);

        $this->assertFalse($this->service()->isAvailable($resource, $appointment));
        $other->resources()->detach($alias);
        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
        $locked = DB::transaction(fn () => $this->service()->lockResource($resource));
        $this->assertTrue($locked->is($resource));
        $this->assertTrue($locked->relationLoaded('person'));
    }

    public function test_the_existing_appointment_allocation_is_excluded_from_database_conflicts(): void
    {
        $appointment = $this->appointment();
        $resource = $this->resource($appointment->organization);
        $appointment->resources()->attach($resource);

        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
        $this->assertSame(1, $appointment->resources()->count());
    }

    public function test_original_buffers_are_used_even_after_appointment_type_buffers_change(): void
    {
        $appointment = $this->appointment();
        $resource = $this->resource($appointment->organization);
        $appointment->update(['blocked_ends_at_utc' => $appointment->ends_at_utc->addMinutes(20)]);
        $appointment->appointmentType->update(['buffer_after_minutes' => 0]);
        $other = $this->appointment($appointment->organization, 'other');
        $other->update([
            'starts_at_utc' => $appointment->ends_at_utc->addMinutes(10),
            'ends_at_utc' => $appointment->ends_at_utc->addHour(),
            'blocked_starts_at_utc' => $appointment->ends_at_utc->addMinutes(10),
            'blocked_ends_at_utc' => $appointment->ends_at_utc->addHour(),
        ]);
        $other->resources()->attach($resource);
        $this->assertFalse($this->service()->isAvailable($resource, $appointment));

        $other->update(['blocked_starts_at_utc' => $appointment->blocked_ends_at_utc]);
        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
    }

    public function test_current_schedule_and_blackout_exceptions_are_enforced(): void
    {
        $appointment = $this->appointment();
        $resource = $this->resource($appointment->organization);
        $schedule = app(AvailabilityScheduleService::class)->save(
            $appointment->organization, AvailabilityScope::Resource, $resource, 'UTC', true,
            [['weekday' => $appointment->starts_at_utc->dayOfWeek, 'start_time' => '10:30', 'end_time' => '12:00']],
        );
        $this->assertFalse($this->service()->isAvailable($resource, $appointment));
        $schedule->rules()->update(['start_time' => '09:00']);
        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
        $schedule->exceptions()->create([
            'mode' => 'unavailable', 'starts_at_utc' => $appointment->starts_at_utc,
            'ends_at_utc' => $appointment->ends_at_utc, 'reason' => 'Away', 'timezone' => 'UTC',
        ]);
        $this->assertFalse($this->service()->isAvailable($resource, $appointment));
    }

    public function test_new_organization_and_resource_holidays_are_not_reused_from_a_previous_check(): void
    {
        $appointment = $this->appointment();
        $resource = $this->resource($appointment->organization);
        $service = $this->service();
        $this->assertTrue($service->isAvailable($resource, $appointment));
        $holiday = $appointment->organization->holidays()->create([
            'name' => 'Closed', 'rule_type' => 'one_time',
            'specific_date' => $appointment->starts_at_utc->toDateString(), 'is_active' => true,
        ]);
        $this->assertFalse($service->isAvailable($resource, $appointment));
        $holiday->delete();
        $this->assertTrue($service->isAvailable($resource, $appointment));

        $appointment->update([
            'starts_at_utc' => CarbonImmutable::parse('2027-07-01 10:00 UTC'),
            'ends_at_utc' => CarbonImmutable::parse('2027-07-01 11:00 UTC'),
            'blocked_starts_at_utc' => CarbonImmutable::parse('2027-07-01 10:00 UTC'),
            'blocked_ends_at_utc' => CarbonImmutable::parse('2027-07-01 11:00 UTC'),
        ]);
        $this->assertTrue($service->isAvailable($resource, $appointment));
        $resource->organizations()->updateExistingPivot($appointment->organization_id, [
            'enforce_holidays' => true, 'holiday_region' => 'CA-ON',
        ]);
        $this->assertFalse($service->isAvailable($resource, $appointment));
    }

    public function test_revoked_sharing_and_inactive_or_unlinked_resources_are_ineligible(): void
    {
        $appointment = $this->appointment();
        $resource = $this->resource(Organization::factory()->create());
        $resource->organizations()->attach($appointment->organization);
        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
        $resource->organizations()->detach($appointment->organization);
        $this->assertFalse($this->service()->isAvailable($resource, $appointment));
        $resource->organizations()->attach($appointment->organization);
        $resource->update(['is_active' => false]);
        $this->assertFalse($this->service()->isAvailable($resource, $appointment));
        $resource->update(['is_active' => true, 'person_id' => null]);
        $this->assertFalse($this->service()->isAvailable($resource, $appointment));
    }

    public function test_a_fresh_calendar_check_receives_the_saved_buffer_and_fails_closed(): void
    {
        $appointment = $this->appointment();
        $appointment->update(['blocked_starts_at_utc' => $appointment->starts_at_utc->subMinutes(25)]);
        $resource = $this->resource($appointment->organization);
        $this->mock(CalendarAvailabilityService::class)->shouldReceive('forResource')->once()
            ->withArgs(fn ($candidate, $type, $start, $end, $fresh): bool => $candidate->is($resource)
                && $type->is($appointment->appointmentType) && $fresh
                && $start->equalTo($appointment->blocked_starts_at_utc)
                && $end->equalTo($appointment->blocked_ends_at_utc))
            ->andReturn([new AvailabilityInterval($appointment->blocked_starts_at_utc, $appointment->starts_at_utc)]);

        $this->expectException(StaffingUnavailableException::class);
        $this->expectExceptionMessage('connected calendar');
        $this->service()->assertAvailable($resource, $appointment);
    }

    public function test_unassigned_members_use_owned_calendar_checks_and_their_default_write_calendar(): void
    {
        $appointment = $this->appointment();
        $resource = $this->resource($appointment->organization);
        $connection = CalendarConnection::create([
            'organization_id' => $appointment->organization_id, 'resource_id' => $resource->getKey(),
            'provider' => 'google', 'access_token' => 'test-token', 'refresh_token' => 'test-refresh',
            'token_expires_at_utc' => now('UTC')->addHour(), 'status' => 'active',
        ]);
        $owned = $this->calendar($connection, 'owned', true, false);
        $write = $this->calendar($connection, 'shared-write', false, true);
        $this->calendar($connection, 'shared-read', false, false);
        $this->mock(CalendarManager::class)->shouldReceive('busyIntervals')->once()
            ->withArgs(fn ($calendars, $start, $end, $fresh): bool => $calendars->modelKeys() === [$owned->getKey()]
                && $fresh && $start->equalTo($appointment->blocked_starts_at_utc)
                && $end->equalTo($appointment->blocked_ends_at_utc))
            ->andReturn([]);

        $this->assertTrue($this->service()->isAvailable($resource, $appointment));
        $selection = app(CalendarSelectionService::class)->forType($appointment->appointmentType, [$resource->getKey()]);
        $this->assertSame([$owned->getKey()], $selection['check']->modelKeys());
        $this->assertSame([$write->getKey()], $selection['write']->modelKeys());
        $this->assertSame(0, $appointment->appointmentType->resources()->count());
        $this->assertSame(0, $appointment->appointmentType->externalCalendars()->count());
    }

    public function test_unexpected_failures_are_not_hidden_as_ordinary_unavailability(): void
    {
        $appointment = $this->appointment();
        $resource = $this->resource($appointment->organization);
        $this->mock(CalendarAvailabilityService::class)->shouldReceive('forResource')
            ->andThrow(new RuntimeException('Unexpected storage failure'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected storage failure');
        $this->service()->isAvailable($resource, $appointment);
    }

    private function service(): StaffingAvailabilityService
    {
        return app(StaffingAvailabilityService::class);
    }

    private function appointment(?Organization $organization = null, string $slug = 'staffing'): Appointment
    {
        $organization ??= Organization::factory()->create(['timezone' => 'UTC']);
        $type = AppointmentType::create([
            'organization_id' => $organization->getKey(), 'name' => $slug, 'slug' => $slug,
            'visibility' => 'public', 'attendance_mode' => 'single', 'capacity' => 1,
            'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'pricing_mode' => 'free', 'is_active' => true,
        ]);
        $rules = array_map(fn (int $weekday): array => ['weekday' => $weekday, 'start_time' => '08:00', 'end_time' => '20:00'], range(0, 6));
        app(AvailabilityScheduleService::class)->save($organization, AvailabilityScope::Organization, $organization, 'UTC', true, $rules);
        $start = CarbonImmutable::parse('2026-12-28 10:00 UTC');

        return $type->appointments()->create([
            'organization_id' => $organization->getKey(), 'starts_at_utc' => $start, 'ends_at_utc' => $start->addHour(),
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->addHour(),
            'scheduling_timezone' => 'UTC', 'duration_value' => 60, 'capacity' => 1, 'status' => 'scheduled',
        ]);
    }

    private function resource(Organization $organization, ?string $personId = null): Resource
    {
        $personId ??= User::factory()->create()->person_id;

        return Resource::create([
            'organization_id' => $organization->getKey(), 'person_id' => $personId,
            'type' => 'person', 'name' => 'Helper', 'timezone' => 'UTC', 'is_active' => true,
        ]);
    }

    private function calendar(CalendarConnection $connection, string $name, bool $owned, bool $defaultWrite): ExternalCalendar
    {
        return ExternalCalendar::create([
            'calendar_connection_id' => $connection->getKey(), 'external_id' => $name,
            'external_id_hash' => hash('sha256', $name, true), 'name' => $name,
            'can_write' => true, 'is_active' => true, 'is_owned' => $owned,
            'is_default_write' => $defaultWrite, 'is_primary' => false,
        ]);
    }
}
