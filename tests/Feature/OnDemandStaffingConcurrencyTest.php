<?php

namespace Tests\Feature;

use App\Domain\Availability\AvailabilityScheduleService;
use App\Domain\Staffing\StaffingAvailabilityService;
use App\Domain\Staffing\StaffingService;
use App\Enums\AvailabilityScope;
use App\Exceptions\StaffingUnavailableException;
use App\Models\AppointmentType;
use App\Models\Booking;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Resource;
use App\Models\ResourceGroup;
use App\Models\StaffingInvitation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/** Separate processes need committed fixtures, so these tests own the test schema. */
class OnDemandStaffingConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-20 12:00 UTC');
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('staffing_parallel');
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            // Subsequent RefreshDatabase classes must see a current, empty schema.
            $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
            RefreshDatabaseState::$migrated = true;
        } finally {
            CarbonImmutable::setTestNow();
            parent::tearDown();
        }
    }

    public function test_parallel_acceptances_cannot_overfill_the_last_group_position(): void
    {
        $this->requireForking();
        [$appointment, $request, $resources] = $this->context();
        $first = app(StaffingService::class)->invite($request, $resources[0]);
        $second = app(StaffingService::class)->invite($request, $resources[1]);

        $results = $this->acceptTogether([$first, $second]);

        $this->assertSame(1, count(array_filter($results, fn ($result) => $result['accepted'])), json_encode($results));
        $this->assertExpectedRejection($results);
        $this->assertSame(1, $request->invitations()->where('status', 'accepted')->count());
        $this->assertSame(1, $request->invitations()->where('status', 'superseded')->count());
        $this->assertSame(1, $appointment->resources()->count());
    }

    public function test_parallel_acceptances_cannot_book_one_person_into_two_overlapping_appointments(): void
    {
        $this->requireForking();
        [$appointment, $request, $resources] = $this->context();
        [$other, $otherRequest] = $this->createSession($appointment->appointmentType, $request->group, 'CONCURRENT02');
        $first = app(StaffingService::class)->invite($request, $resources[0]);
        $second = app(StaffingService::class)->invite($otherRequest, $resources[0]);

        $results = $this->acceptTogether([$first, $second]);

        $this->assertSame(1, count(array_filter($results, fn ($result) => $result['accepted'])), json_encode($results));
        $this->assertExpectedRejection($results);
        $this->assertSame(1, StaffingInvitation::where('status', 'accepted')->count());
        $this->assertSame(1, $appointment->resources()->count() + $other->resources()->count());
    }

    public function test_current_conflict_read_sees_an_allocation_committed_after_a_repeatable_read_snapshot(): void
    {
        [$appointment, $request, $resources] = $this->context();
        [$other] = $this->createSession($appointment->appointmentType, $request->group, 'CONCURRENT02');
        $connection = config('database.default');
        config(['database.connections.staffing_parallel' => config('database.connections.'.$connection)]);
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        try {
            $this->assertSame(0, DB::table('appointment_resources')->count());
            DB::connection('staffing_parallel')->table('appointment_resources')->insert([
                'appointment_id' => $other->getKey(), 'resource_id' => $resources[0]->getKey(),
                'is_required' => true, 'quantity_reserved' => 1,
            ]);
            // This confirms that an ordinary consistent read really is stale.
            $this->assertSame(0, DB::table('appointment_resources')->count());
            $service = app(StaffingAvailabilityService::class);
            $locked = $service->lockResource($resources[0]);
            try {
                $service->assertAvailable($locked, $appointment);
                $this->fail('A newly committed conflicting allocation must block staffing acceptance.');
            } catch (StaffingUnavailableException $exception) {
                $this->assertStringContainsString('already booked or held', $exception->getMessage());
            }
        } finally {
            DB::rollBack();
            DB::purge('staffing_parallel');
        }
    }

    /** @param list<StaffingInvitation> $invitations @return list<array<string,mixed>> */
    private function acceptTogether(array $invitations): array
    {
        // A PDO socket must never be shared between forked PHP processes.
        DB::purge();
        $workers = [];
        try {
            foreach ($invitations as $invitation) {
                $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                $this->assertNotFalse($sockets);
                [$parentSocket, $childSocket] = $sockets;
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid);
                if ($pid === 0) {
                    fclose($parentSocket);
                    foreach ($workers as $worker) {
                        fclose($worker['socket']);
                    }
                    DB::purge();
                    DB::statement('SET SESSION innodb_lock_wait_timeout = 10');
                    fwrite($childSocket, 'R');
                    fread($childSocket, 1);
                    try {
                        app(StaffingService::class)->respond($invitation, 'accepted');
                        $result = ['accepted' => true];
                    } catch (Throwable $exception) {
                        $result = ['accepted' => false, 'exception' => $exception::class, 'message' => $exception->getMessage()];
                    }
                    fwrite($childSocket, json_encode($result, JSON_THROW_ON_ERROR)."\n");
                    fclose($childSocket);
                    DB::purge();
                    exit(0);
                }
                fclose($childSocket);
                stream_set_timeout($parentSocket, 35);
                $workers[] = ['pid' => $pid, 'socket' => $parentSocket, 'reaped' => false];
            }
            foreach ($workers as $worker) {
                $this->assertSame('R', fread($worker['socket'], 1), 'A child process did not reach the response barrier.');
            }
            foreach ($workers as $worker) {
                fwrite($worker['socket'], 'G');
            }
            $results = [];
            foreach ($workers as &$worker) {
                $payload = fgets($worker['socket']);
                $this->assertNotFalse($payload, 'A child response timed out.');
                $results[] = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
                pcntl_waitpid($worker['pid'], $status);
                $worker['reaped'] = true;
                $this->assertTrue(pcntl_wifexited($status));
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            unset($worker);
            DB::purge();

            return $results;
        } finally {
            foreach ($workers as $worker) {
                fclose($worker['socket']);
                if (! $worker['reaped']) {
                    posix_kill($worker['pid'], SIGTERM);
                    pcntl_waitpid($worker['pid'], $status);
                }
            }
        }
    }

    private function requireForking(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill') || ! function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Real concurrent acceptance requires the PHP pcntl and posix extensions on Unix.');
        }
    }

    private function assertExpectedRejection(array $results): void
    {
        foreach ($results as $result) {
            if (! $result['accepted']) {
                $this->assertContains($result['exception'], [RuntimeException::class, StaffingUnavailableException::class], json_encode($results));
            }
        }
    }

    private function context(): array
    {
        $organization = Organization::factory()->create(['timezone' => 'UTC', 'currency' => 'CAD']);
        app(AvailabilityScheduleService::class)->save($organization, AvailabilityScope::Organization, $organization, 'UTC', true,
            array_map(fn ($day) => ['weekday' => $day, 'start_time' => '08:00', 'end_time' => '20:00'], range(0, 6)));
        $type = AppointmentType::create([
            'organization_id' => $organization->getKey(), 'name' => 'Photo session', 'slug' => 'photo-session',
            'visibility' => 'public', 'attendance_mode' => 'single', 'capacity' => 1,
            'duration_mode' => 'fixed', 'duration_unit' => 'minute', 'duration_value' => 60,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'pricing_mode' => 'free',
            'email_verification_mode' => 'none', 'requires_resource_confirmation' => false, 'is_active' => true,
        ]);
        $group = ResourceGroup::create([
            'organization_id' => $organization->getKey(), 'name' => 'Help', 'is_active' => true,
            'escalation_mode' => 'manual', 'response_timeout_minutes' => 120, 'cutoff_minutes' => 60, 'max_invitations' => 20,
        ]);
        $resources = [];
        foreach ([1, 2] as $number) {
            $resources[] = $resource = Resource::create([
                'organization_id' => $organization->getKey(), 'person_id' => User::factory()->create()->person_id,
                'name' => 'Help'.$number, 'type' => 'person', 'timezone' => 'UTC', 'is_active' => true,
            ]);
            $group->members()->attach($resource);
        }
        [$appointment, $request] = $this->createSession($type, $group, 'CONCURRENT01');

        return [$appointment, $request, $resources];
    }

    private function createSession(AppointmentType $type, ResourceGroup $group, string $reference): array
    {
        $start = CarbonImmutable::parse('2026-12-28 10:00 UTC');
        $appointment = $type->appointments()->create([
            'organization_id' => $type->organization_id, 'starts_at_utc' => $start, 'ends_at_utc' => $start->addHour(),
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->addHour(),
            'scheduling_timezone' => 'UTC', 'duration_value' => 60, 'capacity' => 1, 'status' => 'scheduled',
        ]);
        $contact = OrganizationContact::create([
            'organization_id' => $type->organization_id, 'first_name' => 'Client', 'last_name' => $reference,
            'email' => strtolower($reference).'@example.test',
        ]);
        Booking::create([
            'organization_id' => $type->organization_id, 'appointment_type_id' => $type->getKey(),
            'appointment_id' => $appointment->getKey(), 'organization_contact_id' => $contact->getKey(),
            'reference' => $reference, 'status' => 'confirmed', 'attendee_count' => 1, 'booking_timezone' => 'UTC',
            'first_name' => 'Client', 'last_name' => $reference, 'email' => $contact->email, 'email_normalized' => $contact->email,
            'base_price_minor' => 0, 'price_minor' => 0, 'currency' => 'CAD', 'manage_token_hash' => random_bytes(32),
            'requires_resource_confirmation' => false,
        ]);
        $request = $appointment->staffingRequests()->create([
            'organization_id' => $type->organization_id, 'resource_group_id' => $group->getKey(), 'group_name' => $group->name,
            'minimum_staff' => 0, 'desired_staff' => 1, 'escalation_mode' => 'manual',
            'response_timeout_minutes' => 120, 'cutoff_minutes' => 60, 'max_invitations' => 20,
            'starts_at_utc' => $start, 'ends_at_utc' => $start->addHour(), 'activated_at_utc' => now('UTC'), 'status' => 'action_required',
        ]);

        return [$appointment, $request];
    }
}
