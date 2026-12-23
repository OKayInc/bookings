<?php

namespace Tests\Feature;

use App\Enums\MembershipRole;
use App\Models\AppointmentType;
use App\Models\Booking;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class BookingIndexTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Notification::fake();
        $user = User::factory()->create();
        $this->organization = Organization::factory()->create(['timezone' => 'America/Toronto', 'currency' => 'CAD']);
        $this->organization->memberships()->create([
            'person_id' => $user->person_id, 'role' => MembershipRole::Manager, 'status' => 'active',
        ]);
        $this->actingAs($user)->withSession(['active_organization_uuid' => $this->organization->uuid]);
    }

    public function test_default_order_uses_appointment_date_instead_of_booking_creation_date(): void
    {
        $older = $this->booking('2026-12-01 12:00:00', ['created_at' => '2026-11-20 12:00:00']);
        $newer = $this->booking('2026-12-20 12:00:00', ['created_at' => '2026-11-01 12:00:00']);

        $this->get(route('bookings.index'))->assertOk()
            ->assertViewHas('bookings', fn ($rows) => $rows->pluck('uuid')->all() === [$newer->uuid, $older->uuid])
            ->assertSee('aria-sort="descending"', false)
            ->assertSee('2026-12-20 7:00 AM')
            ->assertSee('Dates and times use America/Toronto');
        $this->get(route('bookings.index', ['sort' => 'date', 'direction' => 'asc']))->assertOk()
            ->assertViewHas('bookings', fn ($rows) => $rows->pluck('uuid')->all() === [$older->uuid, $newer->uuid]);
    }

    public function test_each_non_date_header_sorts_in_both_directions(): void
    {
        $alpha = $this->booking('2026-12-01 12:00:00', [
            'reference' => 'AAAA00000001', 'first_name' => 'Alice', 'last_name' => 'Able',
            'status' => 'cancelled', 'payment_status' => 'paid', 'attendee_count' => 1,
        ], $this->type('Alpha'));
        $zulu = $this->booking('2026-12-01 12:00:00', [
            'reference' => 'ZZZZ00000001', 'first_name' => 'Zoe', 'last_name' => 'Zulu',
            'status' => 'confirmed', 'payment_status' => 'unpaid', 'attendee_count' => 3,
        ], $this->type('Zulu'));

        foreach (['reference', 'appointment', 'client', 'status', 'payment', 'attendees'] as $sort) {
            foreach (['asc' => [$alpha->uuid, $zulu->uuid], 'desc' => [$zulu->uuid, $alpha->uuid]] as $direction => $expected) {
                $this->get(route('bookings.index', compact('sort', 'direction')))->assertOk()
                    ->assertViewHas('bookings', fn ($rows) => $rows->pluck('uuid')->all() === $expected);
            }
        }
    }

    public function test_search_matches_reference_full_name_email_phone_and_appointment_name(): void
    {
        $match = $this->booking('2026-12-01 12:00:00', [
            'reference' => 'PORTRAIT0001', 'first_name' => 'Alice', 'last_name' => 'Example',
            'email' => 'alice@example.test', 'phone' => '613-555-0123',
        ], $this->type('Winter portraits'));
        $this->booking('2026-12-02 12:00:00', ['first_name' => 'Bob', 'last_name' => 'Other']);

        foreach (['PORTRAIT0001', 'Alice Example', 'alice@example.test', '613-555-0123', 'Winter portraits', '  Alice Example  '] as $q) {
            $this->get(route('bookings.index', compact('q')))->assertOk()
                ->assertViewHas('bookings', fn ($rows) => $rows->pluck('uuid')->all() === [$match->uuid]);
        }
    }

    public function test_search_treats_wildcards_literally_and_never_leaks_other_organizations(): void
    {
        $literal = $this->booking('2026-12-01 12:00:00', ['first_name' => '100%_!']);
        $this->booking('2026-12-01 12:00:00');
        $otherOrganization = Organization::factory()->create();
        $foreignType = $this->type('Foreign private appointment', $otherOrganization);
        $this->booking('2026-12-01 12:00:00', ['first_name' => '100%_!'], $foreignType);

        foreach (['%', '_', '!', '100%_!'] as $q) {
            $this->get(route('bookings.index', compact('q')))->assertOk()
                ->assertViewHas('bookings', fn ($rows) => $rows->pluck('uuid')->all() === [$literal->uuid])
                ->assertDontSee('Foreign private appointment');
        }
        $this->get(route('bookings.index', ['appointment_type' => $foreignType->uuid]))->assertOk()
            ->assertViewHas('bookings', fn ($rows) => $rows->total() === 0)
            ->assertDontSee('Foreign private appointment');
        $this->get(route('bookings.index', ['q' => "' OR 1=1 --"]))->assertOk()
            ->assertViewHas('bookings', fn ($rows) => $rows->total() === 0);
    }

    public function test_filters_combine_and_date_range_includes_the_whole_local_dst_day(): void
    {
        $type = $this->type('Portraits');
        // Toronto's 2026-11-01 is 25 hours long: 04:00 UTC to 05:00 UTC next day.
        $first = $this->booking('2026-11-01 04:00:00', [], $type);
        $last = $this->booking('2026-11-02 04:59:59', [], $type);
        $this->booking('2026-11-01 03:59:59', [], $type);
        $this->booking('2026-11-02 05:00:00', [], $type);
        $this->booking('2026-11-01 12:00:00', ['status' => 'cancelled'], $type);
        $this->booking('2026-11-01 12:00:00', ['payment_status' => 'paid'], $type);
        $this->booking('2026-11-01 12:00:00', ['first_name' => 'Other'], $type);
        $this->booking('2026-11-01 12:00:00');

        $this->get(route('bookings.index', [
            'q' => 'Test Customer', 'appointment_type' => $type->uuid,
            'status' => 'confirmed', 'payment_status' => 'unpaid',
            'date_from' => '2026-11-01', 'date_to' => '2026-11-01',
        ]))->assertOk()->assertViewHas('bookings', fn ($rows) => $rows->pluck('uuid')->all() === [$last->uuid, $first->uuid]);
    }

    public function test_date_filters_can_be_used_independently(): void
    {
        $before = $this->booking('2026-12-01 04:59:59');
        $after = $this->booking('2026-12-02 05:00:00');
        $this->get(route('bookings.index', ['date_from' => '2026-12-01']))->assertOk()
            ->assertViewHas('bookings', fn ($rows) => $rows->pluck('uuid')->all() === [$after->uuid]);
        $this->get(route('bookings.index', ['date_to' => '2026-12-01']))->assertOk()
            ->assertViewHas('bookings', fn ($rows) => $rows->pluck('uuid')->all() === [$before->uuid]);
    }

    public function test_pagination_preserves_filters_and_sorting_with_stable_ties(): void
    {
        $first = $this->booking('2026-12-01 12:00:00');
        for ($i = 0; $i < 50; $i++) {
            $copy = $first->replicate();
            $copy->reference = sprintf('PAGE%08d', $i);
            $copy->save();
        }
        $query = ['q' => 'Test Customer', 'status' => 'confirmed', 'sort' => 'date', 'direction' => 'asc'];
        $page = $this->get(route('bookings.index', $query))->assertOk();
        $rows = $page->viewData('bookings');
        $this->assertSame(51, $rows->total());
        $this->assertCount(50, $rows->items());
        parse_str(parse_url($rows->nextPageUrl(), PHP_URL_QUERY), $nextQuery);
        foreach ($query as $key => $value) {
            $this->assertSame($value, $nextQuery[$key]);
        }
        $next = $this->get($rows->nextPageUrl())->assertOk();
        $secondRows = $next->viewData('bookings');
        $this->assertCount(1, $secondRows->items());
        $this->assertEmpty(array_intersect($rows->pluck('uuid')->all(), $secondRows->pluck('uuid')->all()));
        $this->get(route('bookings.index', $query))->assertOk()
            ->assertViewHas('bookings', fn ($repeat) => $repeat->pluck('uuid')->all() === $rows->pluck('uuid')->all());

        // Header links keep the filters but reset pagination; clicking When reverses the order.
        $next->assertSee(route('bookings.index', array_merge($query, ['direction' => 'desc'])));
        $next->assertSee(route('bookings.index', array_merge($query, ['sort' => 'client'])));
    }

    public function test_invalid_filters_are_rejected_before_running_the_query(): void
    {
        foreach ([
            ['sort' => 'unknown'], ['direction' => 'sideways'], ['q' => ['array']], ['q' => str_repeat('x', 201)],
            ['appointment_type' => 'invalid'], ['status' => 'invalid'], ['payment_status' => 'invalid'],
            ['date_from' => '2026-02-30'], ['date_to' => 'invalid'],
            ['date_from' => '2026-12-20', 'date_to' => '2026-12-01'],
        ] as $query) {
            $this->getJson(route('bookings.index', $query))->assertUnprocessable();
        }
    }

    public function test_employees_cannot_search_the_booking_list(): void
    {
        $employee = User::factory()->create();
        $this->organization->memberships()->create([
            'person_id' => $employee->person_id, 'role' => MembershipRole::Employee, 'status' => 'active',
        ]);
        $this->actingAs($employee)->get(route('bookings.index', ['q' => 'Test']))->assertForbidden();
    }

    private function type(string $name, ?Organization $organization = null): AppointmentType
    {
        return ($organization ?? $this->organization)->appointmentTypes()->create([
            'name' => $name, 'slug' => (string) Str::uuid(), 'is_active' => true, 'email_verification_mode' => 'none',
        ]);
    }

    private function booking(string $start, array $attributes = [], ?AppointmentType $type = null): Booking
    {
        $createdAt = $attributes['created_at'] ?? null;
        unset($attributes['created_at']);
        $type ??= $this->type('General appointment');
        $start = CarbonImmutable::parse($start, 'UTC');
        $appointment = $type->appointments()->create([
            'organization_id' => $type->organization_id, 'status' => 'scheduled', 'capacity' => 5,
            'starts_at_utc' => $start, 'ends_at_utc' => $start->addHour(), 'duration_value' => 60,
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->addHour(), 'scheduling_timezone' => 'UTC',
        ]);
        $contact = OrganizationContact::create([
            'organization_id' => $type->organization_id, 'first_name' => 'Test',
            'last_name' => 'Customer', 'email' => Str::random(12).'@example.test',
        ]);

        $booking = $appointment->bookings()->create(array_merge([
            'organization_id' => $type->organization_id, 'appointment_type_id' => $type->getKey(),
            'organization_contact_id' => $contact->getKey(), 'reference' => Str::upper(Str::random(12)),
            'status' => 'confirmed', 'payment_status' => 'unpaid', 'attendee_count' => 1,
            'booking_timezone' => 'America/Vancouver', 'price_minor' => 0, 'currency' => 'CAD',
            'first_name' => 'Test', 'last_name' => 'Customer', 'email' => $contact->email,
            'email_normalized' => $contact->email, 'manage_token_hash' => random_bytes(32),
        ], $attributes));
        if ($createdAt !== null) {
            $booking->forceFill(['created_at' => $createdAt])->save();
        }

        return $booking;
    }
}
