<?php

namespace Tests\Feature;

use App\Domain\Availability\AvailabilityScheduleService;
use App\Domain\Coupons\CouponIssuanceService;
use App\Domain\Money\MoneyService;
use App\Enums\AvailabilityScope;
use App\Enums\CouponDeliveryMethod;
use App\Enums\CouponDiscountType;
use App\Enums\CouponStatus;
use App\Models\AppointmentType;
use App\Models\Booking;
use App\Models\Coupon;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CouponBookingHandoffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-24 14:00:00', 'UTC'));
        Notification::fake();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_qr_page_requires_password_before_coupon_can_be_used(): void
    {
        $organization = $this->organization();
        $this->type($organization, 'Portraits');
        $coupon = $this->coupon($organization);
        $url = route('public.coupons.view', $coupon->view_token);

        $this->get($url)->assertOk()->assertDontSee($coupon->code)->assertDontSee('Use this coupon');
        $this->post(route('public.coupons.use', $coupon->view_token))->assertForbidden();
        $this->get(route('public.coupons.appointments', $coupon->view_token))->assertForbidden();
        $this->unlock($coupon);
        $this->get($url)->assertOk()->assertSee($coupon->code)->assertSee('Use this coupon');
    }

    public function test_printed_coupon_page_shows_partial_balance_expiry_and_selected_types(): void
    {
        $organization = $this->organization();
        $type = $this->type($organization, 'Portraits');
        $this->type($organization, 'Other appointment');
        $coupon = $this->coupon($organization, $type, [
            'amount_minor' => 10000,
            'expires_on' => '2027-02-01',
        ]);
        $coupon->update(['remaining_amount_minor' => 4500]);
        $this->unlock($coupon);

        $this->get(route('public.coupons.view', $coupon->view_token))
            ->assertOk()
            ->assertSee('Remaining gift card value')
            ->assertSee(app(MoneyService::class)->format(4500, $organization->currency))
            ->assertSee(app(MoneyService::class)->format(10000, $organization->currency))
            ->assertSee('February 1, 2027')
            ->assertSee('Eligible appointment types:')
            ->assertSee('Portraits')
            ->assertDontSee('Other appointment')
            ->assertSee('Use this coupon');
    }

    public function test_percentage_page_explicitly_says_all_and_never_expires(): void
    {
        $organization = $this->organization();
        $this->type($organization, 'Portraits');
        $coupon = $this->coupon($organization, null, [
            'discount_type' => CouponDiscountType::Percentage,
            'amount_minor' => null,
            'percentage_bps' => 2000,
        ]);
        $this->unlock($coupon);

        $this->get(route('public.coupons.view', $coupon->view_token))
            ->assertOk()
            ->assertSee('20% off')
            ->assertSee('Never expires')
            ->assertSee('ALL appointment types')
            ->assertSee('Use this coupon');
    }

    public function test_single_eligible_type_prefills_code_and_abandoned_quote_does_not_redeem(): void
    {
        $organization = $this->organization();
        $type = $this->type($organization, 'Portraits');
        $this->type($organization, 'Other appointment');
        $coupon = $this->coupon($organization, $type);
        $this->unlock($coupon);

        $this->post(route('public.coupons.use', $coupon->view_token))
            ->assertRedirect($this->appointmentUrl($type).'#booking-scheduler');

        $token = $this->hold($type);
        $this->get(route('public.booking-holds.edit', $token))
            ->assertOk()
            ->assertSee('value="'.$coupon->code.'"', false);

        $this->postJson(route('public.booking-holds.quote', $token), [
            'coupon_code' => $coupon->code,
        ])->assertOk()->assertJsonPath('total_minor', 0);

        // The customer can leave after seeing the quote, or let the hold expire.
        $this->assertSame(CouponStatus::Active, $coupon->fresh()->status);
        $this->assertSame(15000, $coupon->fresh()->remaining_amount_minor);
        $this->assertSame(0, $coupon->redemptions()->count());
        $this->assertSame(0, Booking::count());
    }

    public function test_fixed_gift_card_redeems_once_only_after_booking_is_created(): void
    {
        $organization = $this->organization();
        $type = $this->type($organization, 'Portraits');
        $coupon = $this->coupon($organization, $type);
        $this->unlock($coupon);
        $this->post(route('public.coupons.use', $coupon->view_token))->assertRedirect();
        $token = $this->hold($type);

        $this->postJson(route('public.booking-holds.quote', $token), [
            'coupon_code' => $coupon->code,
        ])->assertOk()->assertJsonPath('total_minor', 0);
        $this->assertSame(0, $coupon->redemptions()->count());

        $this->post(route('public.booking-holds.store', $token), [
            'first_name' => 'Coupon',
            'last_name' => 'Recipient',
            'email' => 'recipient@example.test',
            'coupon_code' => $coupon->code,
        ])->assertRedirect(route('public.bookings.received', Booking::firstOrFail()->reference));

        $this->assertSame(1, $coupon->redemptions()->count());
        $this->assertSame(5000, $coupon->fresh()->remaining_amount_minor);
        $this->assertSame(CouponStatus::Active, $coupon->fresh()->status);
    }

    public function test_percentage_coupon_is_used_once_at_booking_creation(): void
    {
        $organization = $this->organization();
        $type = $this->type($organization, 'Portraits');
        $coupon = $this->coupon($organization, $type, [
            'discount_type' => CouponDiscountType::Percentage,
            'amount_minor' => null,
            'percentage_bps' => 2000,
        ]);
        $this->unlock($coupon);
        $this->post(route('public.coupons.use', $coupon->view_token))->assertRedirect();
        $token = $this->hold($type);

        $this->postJson(route('public.booking-holds.quote', $token), [
            'coupon_code' => $coupon->code,
        ])->assertOk()->assertJsonPath('total_minor', 8000);
        $this->assertSame(CouponStatus::Active, $coupon->fresh()->status);

        $this->post(route('public.booking-holds.store', $token), [
            'first_name' => 'Coupon',
            'last_name' => 'Recipient',
            'email' => 'percentage@example.test',
            'coupon_code' => $coupon->code,
        ])->assertRedirect();

        $this->assertSame(1, $coupon->redemptions()->count());
        $this->assertSame(CouponStatus::Used, $coupon->fresh()->status);
    }

    public function test_chooser_lists_only_eligible_directly_accessible_appointments(): void
    {
        $organization = $this->organization();
        $public = $this->type($organization, 'Portraits');
        $this->type($organization, 'Family portraits');
        $password = $this->type($organization, 'Protected session', 'password_protected');
        $password->update(['access_password' => Hash::make('different-password')]);
        $unlisted = $this->type($organization, 'Unlisted session', 'unlisted');
        $this->type($organization, 'Inactive session')->update(['is_active' => false]);
        $foreign = $this->type(Organization::factory()->create(['slug' => 'other-company']), 'Other company');
        $coupon = $this->coupon($organization);
        $this->unlock($coupon);

        $this->post(route('public.coupons.use', $coupon->view_token))
            ->assertRedirect(route('public.coupons.appointments', $coupon->view_token));

        $this->get(route('public.coupons.appointments', $coupon->view_token))
            ->assertOk()
            ->assertSee('Portraits')
            ->assertSee('Family portraits')
            ->assertSee('Protected session')
            ->assertSee('separate access password')
            ->assertDontSee('Unlisted session')
            ->assertDontSee('Inactive session')
            ->assertDontSee('Other company');

        foreach ([$unlisted, $foreign] as $type) {
            $this->post(route('public.coupons.appointments.choose', [$coupon->view_token, $type]))
                ->assertNotFound();
        }

        $this->post(route('public.coupons.appointments.choose', [$coupon->view_token, $password]))
            ->assertRedirect($this->appointmentUrl($password).'#booking-scheduler');
        $this->get($this->appointmentUrl($password))->assertOk()->assertSee('password protected');

        $this->post(route('public.coupons.appointments.choose', [$coupon->view_token, $public]))
            ->assertRedirect($this->appointmentUrl($public).'#booking-scheduler');
    }

    public function test_coupon_intent_does_not_leak_to_unrelated_booking(): void
    {
        $organization = $this->organization();
        $eligible = $this->type($organization, 'Portraits');
        $unrelated = $this->type($organization, 'Other appointment');
        $coupon = $this->coupon($organization, $eligible);
        $this->unlock($coupon);
        $this->post(route('public.coupons.use', $coupon->view_token))->assertRedirect();

        // A different appointment is booked first; that must not inherit this coupon.
        $token = $this->hold($unrelated);
        $this->get(route('public.booking-holds.edit', $token))
            ->assertOk()
            ->assertDontSee('value="'.$coupon->code.'"', false);

        // The discarded intent must not silently follow a later hold either.
        $eligibleToken = $this->hold($eligible);
        $this->get(route('public.booking-holds.edit', $eligibleToken))
            ->assertOk()
            ->assertDontSee('value="'.$coupon->code.'"', false);
        $this->assertSame(0, $coupon->redemptions()->count());
    }

    public function test_expired_or_used_coupon_cannot_start_booking(): void
    {
        $organization = $this->organization();
        $this->type($organization, 'Portraits');
        $expired = $this->coupon($organization, null, ['expires_on' => '2026-08-23']);
        $this->unlock($expired);
        $this->get(route('public.coupons.view', $expired->view_token))
            ->assertOk()->assertSee('Expired')->assertDontSee('Use this coupon');
        $this->post(route('public.coupons.use', $expired->view_token))
            ->assertRedirect(route('public.coupons.view', $expired->view_token));

        $used = $this->coupon($organization);
        $used->update(['status' => CouponStatus::Used->value]);
        $this->unlock($used);
        $this->get(route('public.coupons.view', $used->view_token))
            ->assertOk()->assertDontSee('Use this coupon');
        $this->post(route('public.coupons.use', $used->view_token))
            ->assertRedirect(route('public.coupons.view', $used->view_token));
    }

    public function test_coupon_is_revalidated_if_used_elsewhere_before_final_submit(): void
    {
        $organization = $this->organization();
        $type = $this->type($organization, 'Portraits');
        $coupon = $this->coupon($organization, $type);
        $this->unlock($coupon);
        $this->post(route('public.coupons.use', $coupon->view_token))->assertRedirect();
        $token = $this->hold($type);
        $this->get(route('public.booking-holds.edit', $token))
            ->assertOk()->assertSee('value="'.$coupon->code.'"', false);

        $coupon->update(['status' => CouponStatus::Used->value]);
        $this->postJson(route('public.booking-holds.quote', $token), ['coupon_code' => $coupon->code])
            ->assertUnprocessable();

        $this->post(route('public.booking-holds.store', $token), [
            'first_name' => 'Coupon',
            'last_name' => 'Recipient',
            'email' => 'late@example.test',
            'coupon_code' => $coupon->code,
        ])->assertSessionHasErrors('booking');

        $this->assertSame(0, Booking::count());
        $this->assertSame(0, $coupon->redemptions()->count());
    }

    private function organization(): Organization
    {
        return Organization::factory()->create([
            'slug' => 'coupon-handoff',
            'currency' => 'CAD',
            'timezone' => 'America/Toronto',
        ]);
    }

    private function type(Organization $organization, string $name, string $visibility = 'public'): AppointmentType
    {
        return AppointmentType::create([
            'organization_id' => $organization->getKey(),
            'name' => $name,
            'slug' => (string) str($name)->slug(),
            'visibility' => $visibility,
            'attendance_mode' => 'single',
            'capacity' => 1,
            'duration_mode' => 'fixed',
            'duration_unit' => 'minute',
            'duration_value' => 60,
            'start_interval_minutes' => 60,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
            'pricing_mode' => 'fixed',
            'fixed_price_minor' => 10000,
            'email_verification_mode' => 'none',
            'is_active' => true,
        ]);
    }

    private function coupon(Organization $organization, ?AppointmentType $only = null, array $overrides = []): Coupon
    {
        $creator = User::factory()->create()->person;

        return app(CouponIssuanceService::class)->manual($organization, $creator, [
            ...[
                'discount_type' => CouponDiscountType::Fixed,
                'amount_minor' => 15000,
                'percentage_bps' => null,
                'applies_to_all' => $only === null,
                'expires_on' => null,
                'recipient_name' => null,
                'recipient_email' => null,
                'message' => null,
                'delivery_method' => CouponDeliveryMethod::Print,
            ],
            ...$overrides,
        ], 'protected-pass', $only === null ? [] : [$only->getKey()]);
    }

    private function unlock(Coupon $coupon): void
    {
        $this->post(route('public.coupons.unlock', $coupon->view_token), [
            'password' => 'protected-pass',
        ])->assertRedirect(route('public.coupons.view', $coupon->view_token));
    }

    private function appointmentUrl(AppointmentType $type): string
    {
        return route('public.appointment-types.show', [
            'organizationSlug' => $type->organization->slug,
            'appointmentSlug' => $type->slug,
        ]);
    }

    private function hold(AppointmentType $type): string
    {
        $organization = $type->organization;
        app(AvailabilityScheduleService::class)->save(
            $organization,
            AvailabilityScope::Organization,
            $organization,
            'America/Toronto',
            true,
            [['weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00']],
        );
        $payload = [
            'access_mode' => 'direct',
            'timezone' => 'America/Toronto',
            'date' => '2026-08-31',
            'duration_value' => 60,
            'attendee_count' => 1,
        ];
        $slots = $this->getJson(route('public.booking.slots', $type).'?'.http_build_query($payload))
            ->assertOk();
        $start = $slots->json('slots.0.starts_at_utc');
        $this->assertNotEmpty($start);

        $hold = $this->postJson(route('public.booking.holds.store', $type), [
            'access_mode' => 'direct',
            'timezone' => 'America/Toronto',
            'starts_at_utc' => $start,
            'duration_value' => 60,
            'attendee_count' => 1,
        ])->assertOk();

        return basename((string) parse_url($hold->json('continue_url'), PHP_URL_PATH));
    }
}
