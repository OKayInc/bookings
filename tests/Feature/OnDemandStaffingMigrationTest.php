<?php

namespace Tests\Feature;

use App\Enums\ResourceConfirmationStatus;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Booking;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Resource;
use App\Models\ResourceConfirmation;
use App\Models\ResourceGroup;
use App\Models\StaffingRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** DDL runs outside RefreshDatabase transactions; this class owns its isolated test schema. */
class OnDemandStaffingMigrationTest extends TestCase
{
    public function test_upgrade_preserves_populated_legacy_appointments_and_refuses_to_erase_new_history(): void
    {
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        Notification::fake();
        $migration = require database_path('migrations/2026_12_20_000001_add_on_demand_staffing.php');

        try {
            $migration->down();
            $this->assertFalse(Schema::hasTable('staffing_requests'));
            $this->assertFalse(Schema::hasColumn('appointments', 'staffing_snapshotted_at_utc'));

            $organization = Organization::factory()->create();
            $user = User::factory()->create();
            $resource = Resource::create([
                'organization_id' => $organization->getKey(), 'person_id' => $user->person_id,
                'type' => 'person', 'name' => 'Existing photographer', 'is_active' => true,
            ]);
            $type = AppointmentType::create([
                'organization_id' => $organization->getKey(), 'name' => 'Existing photo appointment', 'slug' => 'existing-photo',
                'visibility' => 'public', 'attendance_mode' => 'single', 'capacity' => 1,
                'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60,
                'buffer_before_minutes' => 15, 'buffer_after_minutes' => 20,
                'pricing_mode' => 'free', 'requires_resource_confirmation' => true, 'is_active' => true,
            ]);
            $type->resources()->attach($resource->getKey(), ['is_required' => true, 'requirement_mode' => 'replacement', 'replacement_group' => 'Help']);
            $start = now('UTC')->addDays(10);
            $appointment = Appointment::create([
                'organization_id' => $organization->getKey(), 'appointment_type_id' => $type->getKey(),
                'starts_at_utc' => $start, 'ends_at_utc' => $start->copy()->addHour(),
                'blocked_starts_at_utc' => $start->copy()->subMinutes(15), 'blocked_ends_at_utc' => $start->copy()->addMinutes(80),
                'scheduling_timezone' => 'America/Toronto', 'duration_value' => 60, 'capacity' => 1, 'status' => 'scheduled',
            ]);
            $appointment->resources()->attach($resource->getKey(), ['is_required' => true, 'replacement_group' => 'Help']);
            $contact = OrganizationContact::create([
                'organization_id' => $organization->getKey(), 'first_name' => 'Existing', 'last_name' => 'Client', 'email' => 'existing@example.test',
            ]);
            $booking = Booking::create([
                'organization_id' => $organization->getKey(), 'appointment_type_id' => $type->getKey(), 'appointment_id' => $appointment->getKey(),
                'organization_contact_id' => $contact->getKey(), 'reference' => 'UPGRADE00001',
                'status' => 'confirmed', 'attendee_count' => 1, 'booking_timezone' => 'America/Toronto',
                'first_name' => 'Existing', 'last_name' => 'Client', 'email' => 'existing@example.test', 'email_normalized' => 'existing@example.test',
                'base_price_minor' => 5000, 'price_minor' => 5000, 'currency' => 'CAD', 'manage_token_hash' => random_bytes(32),
                'requires_resource_confirmation' => true,
            ]);
            ResourceConfirmation::create([
                'organization_id' => $organization->getKey(), 'booking_id' => $booking->getKey(), 'appointment_id' => $appointment->getKey(),
                'resource_id' => $resource->getKey(), 'person_id' => $user->person_id, 'is_required' => true,
                'replacement_group' => 'Help', 'status' => ResourceConfirmationStatus::Accepted,
                'response_token_hash' => random_bytes(32), 'responded_at_utc' => now('UTC'),
            ]);
            $before = $this->legacySnapshot();
            $migration->up();
            $after = $this->legacySnapshot();
            foreach ($after['appointments'] as &$row) {
                $this->assertNull($row['staffing_snapshotted_at_utc']);
                unset($row['staffing_snapshotted_at_utc']);
            }
            unset($row);
            $this->assertSame($before, $after, 'The additive migration must preserve every existing allocation, confirmation, booking status, and amount.');
            $this->assertSame(0, StaffingRequest::count());
            $this->assertSame(0, ResourceGroup::count());

            $group = ResourceGroup::create(['organization_id' => $organization->getKey(), 'name' => 'New group'])->fresh();
            StaffingRequest::create([
                'organization_id' => $organization->getKey(), 'appointment_id' => $appointment->getKey(), 'resource_group_id' => $group->getKey(),
                'group_name' => 'New group', 'minimum_staff' => 0, 'desired_staff' => 1, 'escalation_mode' => 'manual',
                'response_timeout_minutes' => 120, 'cutoff_minutes' => 60, 'max_invitations' => 20,
                'starts_at_utc' => $appointment->starts_at_utc, 'ends_at_utc' => $appointment->ends_at_utc, 'status' => 'waiting',
            ]);
            try {
                $migration->down();
                $this->fail('Rolling back an already-used staffing schema must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('history', $exception->getMessage());
            }
            $this->assertTrue(Schema::hasTable('staffing_requests'));
            $this->assertSame(1, StaffingRequest::count());
            $this->assertSame('confirmed', $booking->fresh()->status->value);
        } finally {
            // Leave a current, empty schema for any subsequent RefreshDatabase tests.
            $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
            RefreshDatabaseState::$migrated = true;
        }
    }

    /** @return array<string,array<int,array<string,mixed>>> */
    private function legacySnapshot(): array
    {
        $result = [];
        foreach (['appointments', 'appointment_resources', 'appointment_type_resources', 'bookings', 'resource_confirmations', 'resources'] as $table) {
            $result[$table] = DB::table($table)->get()->map(fn ($row): array => (array) $row)->all();
        }
        return $result;
    }
}
