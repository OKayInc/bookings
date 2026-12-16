<?php

namespace Tests\Feature;

use App\Domain\Availability\AvailabilityInterval;
use App\Domain\Availability\AvailabilityService;
use App\Domain\Calendars\CalendarAvailabilityService;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Organization;
use App\Models\Resource;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class ReopenAppointmentAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_slot_without_resources_respects_live_holds_but_ignores_expired_ones(): void
    {
        $original = $this->appointment();
        $hold = $original->appointmentType->bookingHolds()->create([
            'organization_id' => $original->organization_id, 'token_hash' => random_bytes(32),
            'starts_at_utc' => $original->starts_at_utc, 'ends_at_utc' => $original->ends_at_utc,
            'blocked_starts_at_utc' => $original->starts_at_utc, 'blocked_ends_at_utc' => $original->ends_at_utc,
            'booking_timezone' => 'UTC', 'duration_value' => 60, 'attendee_count' => 1,
            'status' => 'active', 'expires_at_utc' => now('UTC')->subMinute(),
        ]);
        $availability = app(AvailabilityService::class);
        $availability->assertCanReopen($original);

        $hold->update(['expires_at_utc' => now('UTC')->addMinute()]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already booked or held');
        $availability->assertCanReopen($original);
    }

    public function test_reopening_checks_the_original_buffer_and_resources_across_appointment_types(): void
    {
        $original = $this->appointment();
        $resource = $this->resource($original);
        $other = $this->appointment($original->organization, 'other');
        $other->update([
            'status' => 'scheduled', 'starts_at_utc' => $original->ends_at_utc,
            'ends_at_utc' => $original->ends_at_utc->addHour(),
            'blocked_starts_at_utc' => $original->ends_at_utc,
            'blocked_ends_at_utc' => $original->ends_at_utc->addHour(),
        ]);
        $other->resources()->attach($resource);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Room');
        app(AvailabilityService::class)->assertCanReopen($original);
    }

    public function test_an_event_with_no_matching_active_occurrence_stays_cancelled(): void
    {
        $original = $this->appointment();
        $original->update(['ticketing_enabled' => true]);
        $original->appointmentType->update(['attendance_mode' => 'group', 'ticketing_enabled' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('original event');
        app(AvailabilityService::class)->assertCanReopen($original);
    }

    public function test_an_exclusive_slot_cannot_be_reopened_if_another_session_has_taken_its_place(): void
    {
        $original = $this->appointment();
        $replacement = $original->replicate();
        $replacement->status = 'scheduled';
        $replacement->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already booked or held');
        app(AvailabilityService::class)->assertCanReopen($original);
    }

    public function test_equipment_must_have_the_full_original_quantity_available(): void
    {
        $original = $this->appointment();
        $resource = $this->resource($original, 3);
        $other = $this->appointment($original->organization, 'other');
        $other->update(['status' => 'scheduled']);
        $other->resources()->attach($resource, ['quantity_reserved' => 1]);
        $availability = app(AvailabilityService::class);
        $availability->assertCanReopen($original);

        $other->resources()->updateExistingPivot($resource->getKey(), ['quantity_reserved' => 2]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Chairs');
        $availability->assertCanReopen($original);
    }

    public function test_revoked_resource_sharing_blocks_reopening(): void
    {
        $original = $this->appointment();
        $resource = Resource::create([
            'organization_id' => Organization::factory()->create()->getKey(),
            'type' => 'room', 'name' => 'Shared room', 'is_active' => true,
        ]);
        $resource->organizations()->attach($original->organization);
        $original->resources()->attach($resource);
        $resource->organizations()->detach($original->organization);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no longer shared');
        app(AvailabilityService::class)->assertCanReopen($original);
    }

    public function test_calendar_check_is_fresh_and_includes_original_buffers(): void
    {
        $original = $this->appointment();
        $resource = $this->resource($original);
        $this->mock(CalendarAvailabilityService::class)->shouldReceive('forResource')->once()
            ->withArgs(fn ($assigned, $type, $start, $end, $fresh) => $assigned->is($resource)
                && $type->is($original->appointmentType) && $fresh
                && $start->equalTo($original->blocked_starts_at_utc) && $end->equalTo($original->blocked_ends_at_utc))
            ->andReturn([new AvailabilityInterval($original->ends_at_utc, $original->blocked_ends_at_utc)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Room');
        app(AvailabilityService::class)->assertCanReopen($original);
    }

    private function appointment(?Organization $organization = null, string $slug = 'original'): Appointment
    {
        $organization ??= Organization::factory()->create(['timezone' => 'UTC']);
        $type = AppointmentType::create([
            'organization_id' => $organization->getKey(), 'name' => $slug, 'slug' => $slug,
            'visibility' => 'public', 'attendance_mode' => 'single', 'capacity' => 1,
            'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'pricing_mode' => 'free', 'is_active' => true,
        ]);
        $start = CarbonImmutable::now('UTC')->addDays(7)->setTime(10, 0);
        return $type->appointments()->create([
            'organization_id' => $organization->getKey(), 'starts_at_utc' => $start, 'ends_at_utc' => $start->addHour(),
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->addMinutes(75),
            'scheduling_timezone' => 'UTC', 'duration_value' => 60, 'capacity' => 1, 'status' => 'cancelled',
        ]);
    }

    private function resource(Appointment $appointment, int $quantity = 1): Resource
    {
        $resource = Resource::create([
            'organization_id' => $appointment->organization_id, 'is_active' => true,
            'type' => $quantity > 1 ? 'equipment' : 'room', 'name' => $quantity > 1 ? 'Chairs' : 'Room',
            'quantity_enabled' => $quantity > 1, 'inventory_quantity' => $quantity > 1 ? 4 : 1,
        ]);
        $appointment->resources()->attach($resource, ['quantity_reserved' => $quantity]);
        return $resource;
    }
}
