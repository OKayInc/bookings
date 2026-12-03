<?php

namespace Tests\Feature;

use App\Enums\AvailabilityScope;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Models\AppointmentType;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentTypeDuplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_duplicate_an_appointment_type_as_an_inactive_copy(): void
    {
        [$user, $organization] = $this->ownerContext();
        $source = $this->appointmentType($organization);
        $schedule = $source->availabilitySchedules()->create([
            'organization_id' => $organization->getKey(),
            'scope_type' => AvailabilityScope::AppointmentType->value,
            'timezone' => 'America/Toronto',
            'is_active' => true,
        ]);
        $schedule->rules()->create([
            'weekday' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'sort_order' => 1,
        ]);
        $this->actingAs($user)->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('appointment-types.duplicate', $source))
            ->assertSessionHas('success');

        $copy = $organization->appointmentTypes()->where('slug', 'session-copy')->firstOrFail();
        $this->assertNotSame($source->uuid, $copy->uuid);
        $this->assertSame('Session (Copy)', $copy->name);
        $this->assertFalse($copy->is_active);
        $this->assertTrue($source->fresh()->is_active);
        $this->assertNotSame($source->public_token, $copy->public_token);
        $this->assertNotEmpty($copy->public_token);
        $this->assertSame($source->duration_value, $copy->duration_value);
        $newSchedule = $copy->availabilitySchedules()->firstOrFail();
        $this->assertNotSame($schedule->uuid, $newSchedule->uuid);
        $this->assertSame(1, $newSchedule->rules()->count());
        $this->assertSame(0, $copy->bookings()->count());
        $copy->update(['duration_value' => 90]);
        $this->assertSame(60, $source->fresh()->duration_value);

        $this->post(route('appointment-types.duplicate', $source))->assertSessionHas('success');
        $this->assertTrue($organization->appointmentTypes()->where('slug', 'session-copy-2')->exists());
    }

    public function test_cannot_duplicate_a_type_from_another_organization(): void
    {
        [$user, $organization] = $this->ownerContext();
        $source = $this->appointmentType(Organization::factory()->create(['currency' => 'CAD']));
        $this->actingAs($user)->withSession(['active_organization_uuid' => $organization->uuid])
            ->post(route('appointment-types.duplicate', $source))->assertNotFound();
        $this->assertSame(0, $organization->appointmentTypes()->count());
    }

    private function appointmentType(Organization $organization): AppointmentType
    {
        return $organization->appointmentTypes()->create([
            'name' => 'Session', 'slug' => 'session', 'visibility' => 'unlisted',
            'public_token' => str_repeat('a', 48),
            'attendance_mode' => 'single', 'capacity' => 1,
            'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
            'pricing_mode' => 'free', 'is_active' => true,
        ]);
    }

    private function ownerContext(): array
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->create(['currency' => 'CAD']);
        OrganizationMembership::create([
            'organization_id' => $organization->getKey(),
            'person_id' => $user->person_id,
            'role' => MembershipRole::Owner,
            'status' => MembershipStatus::Active,
        ]);

        return [$user, $organization];
    }
}
