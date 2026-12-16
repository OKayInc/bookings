<?php

namespace Tests\Feature;

use App\Domain\Bookings\BookingCancellationService;
use App\Domain\Payments\OfflineBookingPaymentService;
use App\Domain\Payments\PaymentRefundService;
use App\Enums\AppointmentStatus;
use App\Enums\BookingStatus;
use App\Enums\MembershipRole;
use App\Jobs\SyncAppointmentIntegrations;
use App\Models\Booking;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Resource;
use App\Models\User;
use App\Notifications\BookingStatusChangedEmail;
use App\Notifications\VerifyBookingEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class BookingRestorationTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_restore_the_same_booking_and_appointment_once(): void
    {
        [$booking, $user] = $this->fixture();
        $booking->update(['status' => 'confirmed', 'cancelled_at_utc' => null, 'cancellation_origin' => null]);
        $booking->appointment->update(['status' => 'scheduled']);
        app(BookingCancellationService::class)->cancelByStaff($booking, 'Wrong customer');
        $this->assertSame(AppointmentStatus::Cancelled, $booking->fresh()->appointment->status);
        DB::table('appointment_sync_requests')->delete();
        Bus::fake([SyncAppointmentIntegrations::class]);
        Notification::fake();

        $page = route('bookings.show', $booking);
        $restore = route('bookings.restore', $booking);
        $this->get($page)->assertOk()->assertSee('Restore booking')->assertSee($restore)->assertSee('Wrong customer');
        $this->post($restore)->assertRedirect($page)->assertSessionHas('success');
        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::Confirmed, $fresh->status);
        $this->assertSame(AppointmentStatus::Scheduled, $fresh->appointment->status);
        $this->assertSame($booking->appointment_id, $fresh->appointment_id);
        $this->assertSame($booking->reference, $fresh->reference);
        $this->assertSame($booking->manage_token_hash, $fresh->manage_token_hash);
        $this->assertNull($fresh->cancelled_at_utc);
        $this->assertNull($fresh->cancellation_origin);
        $this->assertNull($fresh->cancellation_reason);
        $this->assertNull($fresh->expires_at_utc);
        $this->assertDatabaseHas('appointment_sync_requests', ['appointment_id' => $fresh->appointment_id]);
        Bus::assertDispatched(SyncAppointmentIntegrations::class, fn ($job) => $job->appointmentUuid === $fresh->appointment->uuid);
        $action = $fresh->paymentActions()->sole();
        $this->assertSame('booking_restored', $action->action);
        $this->assertSame($user->person_id, $action->actor_person_id);
        $this->assertSame('Wrong customer', $action->metadata['cancellation_reason']);

        $this->get($page)->assertOk()->assertDontSee($restore)->assertSee('Administrative cancellation');
        $this->post($restore)->assertSessionHas('error');
        $this->assertSame(1, $booking->paymentActions()->count());
        Notification::assertSentOnDemand(BookingStatusChangedEmail::class, function ($notification, $channels, $notifiable) use ($booking) {
            return $notifiable->routes['mail'] === $booking->email
                && str_contains($notification->toMail($notifiable)->introLines[0], 'restored');
        });
        Notification::assertCount(1);
    }

    public function test_old_payment_timeouts_return_to_the_warning_list_until_payment_is_verified(): void
    {
        [$booking, $user] = $this->fixture();
        $booking->update(['cancellation_origin' => 'payment_timeout', 'price_minor' => 5000, 'initial_payment_due_minor' => 2000]);
        $this->post(route('bookings.restore', $booking))->assertSessionHas('success');
        $this->artisan('appointments:expire-pending-bookings')->assertSuccessful();
        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::PendingPayment, $fresh->status);
        $this->assertTrue($fresh->expires_at_utc->isPast());
        $this->assertSame(0, $fresh->netPaidMinor());
        $this->get(route('dashboard'))->assertSee('Overdue initial payments (1)')->assertSee('CAD 20.00');
        app(OfflineBookingPaymentService::class)->recordReceipt($fresh, 2000, $user->person, (string) Str::uuid());
        $this->assertSame(BookingStatus::Confirmed, $booking->fresh()->status);
        $this->get(route('dashboard'))->assertDontSee('Overdue initial payments');
    }

    public function test_email_verification_is_reissued_and_can_be_completed(): void
    {
        [$booking] = $this->fixture();
        $booking->appointmentType->update(['email_verification_mode' => 'before_confirmation']);
        $booking->update(['cancellation_origin' => 'email_verification_timeout']);
        $this->post(route('bookings.restore', $booking))->assertSessionHas('success');
        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::PendingEmailVerification, $fresh->status);
        $this->assertTrue($fresh->email_verification_expires_at_utc->isFuture());
        $this->assertTrue($fresh->expires_at_utc->equalTo($fresh->email_verification_expires_at_utc));
        $url = null;
        Notification::assertSentOnDemand(VerifyBookingEmail::class, function ($notice, $channels, $notifiable) use (&$url) {
            $url = $notice->toMail($notifiable)->actionUrl;
            return true;
        });
        Notification::assertCount(1);
        $this->get($url)->assertRedirect();
        $this->assertSame(BookingStatus::Confirmed, $booking->fresh()->status);
    }

    public function test_a_missed_offline_payment_keeps_its_due_date_until_staff_cancel_manually(): void
    {
        [$booking] = $this->fixture();
        $deadline = CarbonImmutable::now('UTC')->subHours(3)->startOfMinute();
        $booking->forceFill([
            'cancellation_origin' => 'payment_timeout', 'price_minor' => 4000, 'initial_payment_due_minor' => 1500,
            'offline_payment_selected_at_utc' => $deadline->subDay(),
            'offline_payment_deadline_at_utc' => $deadline, 'payment_expiry_notified_at_utc' => $deadline,
        ])->save();

        $this->post(route('bookings.restore', $booking))->assertSessionHas('success');
        $this->artisan('appointments:expire-pending-bookings')->assertSuccessful();
        $this->assertTrue($booking->fresh()->expires_at_utc->equalTo($deadline));
        $this->get(route('dashboard'))->assertSee('Overdue initial payments (1)')->assertSee('CAD 15.00');
        $this->post(route('bookings.cancel', $booking), ['reason' => 'Payment never arrived'])->assertSessionHas('success');
        $this->get(route('dashboard'))->assertDontSee('Overdue initial payments');
        $this->assertSame('staff', $booking->fresh()->cancellation_origin);
        $this->assertSame(AppointmentStatus::Cancelled, $booking->fresh()->appointment->status);
    }

    public function test_declined_approval_rolls_back_the_appointment_and_preserves_the_cancellation(): void
    {
        [$booking, $manager] = $this->fixture();
        $booking->update(['requires_event_approval' => true, 'cancellation_reason' => 'Unavailable']);
        $booking->eventAdmissionApprovals()->create([
            'organization_id' => $booking->organization_id, 'coordinator_person_id' => $manager->person_id,
            'recipient_email' => $manager->email, 'status' => 'declined', 'response_token_hash' => random_bytes(32),
        ]);

        $this->post(route('bookings.restore', $booking))->assertSessionHas('error');
        $booking->refresh();
        $this->assertSame(BookingStatus::Cancelled, $booking->status);
        $this->assertSame(AppointmentStatus::Cancelled, $booking->appointment->status);
        $this->assertSame('Unavailable', $booking->cancellation_reason);
        $this->assertSame(0, $booking->paymentActions()->count());
        Notification::assertNothingSent();
    }

    public function test_outstanding_approvals_are_preserved_and_declined_bookings_cannot_be_restored(): void
    {
        [$booking] = $this->fixture();
        $booking->update(['requires_event_approval' => true]);
        $this->post(route('bookings.restore', $booking))->assertSessionHas('success');
        $this->assertSame(BookingStatus::PendingEventApproval, $booking->fresh()->status);
        $booking->update(['status' => 'declined']);
        $this->post(route('bookings.restore', $booking))->assertSessionHas('error');
        $this->assertSame(BookingStatus::Declined, $booking->fresh()->status);
        $this->get(route('bookings.show', $booking))->assertDontSee('Restore booking');
    }

    public function test_restore_does_not_displace_another_customers_booking_or_hold(): void
    {
        [$booking] = $this->fixture();
        $appointment = $booking->appointment;
        $appointment->update(['status' => 'scheduled', 'capacity' => 2]);
        $booking->appointmentType->update(['attendance_mode' => 'group', 'capacity' => 2]);
        $other = $booking->replicate();
        $other->fill(['reference' => 'OTHERCLIENT1', 'status' => 'confirmed'])->save();
        $hold = $appointment->bookingHolds()->create([
            'organization_id' => $booking->organization_id, 'appointment_type_id' => $booking->appointment_type_id,
            'token_hash' => random_bytes(32), 'starts_at_utc' => $appointment->starts_at_utc,
            'ends_at_utc' => $appointment->ends_at_utc, 'blocked_starts_at_utc' => $appointment->starts_at_utc,
            'blocked_ends_at_utc' => $appointment->ends_at_utc, 'booking_timezone' => 'UTC',
            'duration_value' => 60, 'attendee_count' => 1, 'status' => 'active', 'expires_at_utc' => now('UTC')->addMinute(),
        ]);

        $this->post(route('bookings.restore', $booking))->assertSessionHas('error');
        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status);
        $this->assertSame(BookingStatus::Confirmed, $other->fresh()->status);
        $this->assertSame(0, $booking->paymentActions()->count());
        Notification::assertNothingSent();
        $hold->update(['status' => 'released']);
        $this->post(route('bookings.restore', $booking))->assertSessionHas('success');
        $this->assertSame(0, $appointment->remainingCapacity());
    }

    public function test_a_pending_refund_blocks_restore_and_a_completed_one_stays_on_the_ledger(): void
    {
        [$booking, $user] = $this->fixture();
        $booking->update(['cancellation_origin' => 'payment_timeout', 'price_minor' => 2500, 'initial_payment_due_minor' => 2500]);
        $offline = app(OfflineBookingPaymentService::class);
        $receipt = $offline->recordReceipt($booking, 2500, $user->person, (string) Str::uuid(), recordLate: true);
        $refund = app(PaymentRefundService::class)->refundAmount($booking, 2500, 'Return payment')->sole();
        $this->get(route('bookings.show', $booking))->assertSee('A refund is pending')->assertDontSee('Restore booking');
        $this->post(route('bookings.restore', $booking))->assertSessionHas('error');
        $this->assertSame(AppointmentStatus::Cancelled, $booking->fresh()->appointment->status);
        $offline->recordRefund($booking, $refund->uuid, $user->person, (string) Str::uuid(), 'Returned');
        $this->post(route('bookings.restore', $booking))->assertSessionHas('success');
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        $this->assertSame(2500, $booking->fresh()->initialOutstandingMinor());
        $this->assertSame(1, $receipt->refunds()->count());
        $this->assertSame(1, $booking->payments()->count());
    }

    public function test_restoring_a_paid_booking_prevents_stale_cancellation_refunds(): void
    {
        [$booking, $user] = $this->fixture();
        $booking->update(['cancellation_origin' => 'payment_timeout', 'staff_refund_percentage_bps' => 10000,
            'price_minor' => 2500, 'initial_payment_due_minor' => 2500]);
        $receipt = app(OfflineBookingPaymentService::class)->recordReceipt(
            $booking, 2500, $user->person, (string) Str::uuid(), recordLate: true,
        );
        $this->post(route('bookings.restore', $booking))->assertSessionHas('success');
        $this->assertSame(BookingStatus::Confirmed, $booking->fresh()->status);
        $refunds = app(PaymentRefundService::class);
        $this->assertEmpty($refunds->refundForCancellation($booking));
        $this->assertEmpty($refunds->refundTransactionBalance($receipt, 'Late capture'));
        $this->assertSame(0, $booking->refunds()->count());
    }

    public function test_assigned_employees_and_managers_of_other_organizations_cannot_restore(): void
    {
        [$booking, $employee] = $this->fixture(MembershipRole::Employee);
        $resource = Resource::create(['organization_id' => $booking->organization_id, 'person_id' => $employee->person_id,
            'name' => 'Assigned employee', 'type' => 'person', 'is_active' => true]);
        $booking->appointment->resources()->attach($resource);
        $this->get(route('bookings.show', $booking))->assertOk()->assertDontSee('Restore booking');
        $this->post(route('bookings.restore', $booking))->assertForbidden();
        $this->fixture();
        $this->post(route('bookings.restore', $booking))->assertNotFound();
        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status);
        Notification::assertNothingSent();
    }

    private function fixture(MembershipRole $role = MembershipRole::Manager): array
    {
        Notification::fake();
        $user = User::factory()->create();
        $organization = Organization::factory()->create(['timezone' => 'America/Toronto', 'currency' => 'CAD']);
        $organization->memberships()->create(['person_id' => $user->person_id, 'role' => $role, 'status' => 'active']);
        $this->actingAs($user)->withSession(['active_organization_uuid' => $organization->uuid]);
        $type = $organization->appointmentTypes()->create([
            'name' => 'Portraits', 'slug' => 'portraits', 'is_active' => true, 'email_verification_mode' => 'none',
        ]);
        $start = CarbonImmutable::now('UTC')->addDays(2)->startOfHour();
        $appointment = $type->appointments()->create([
            'organization_id' => $organization->getKey(), 'status' => 'cancelled', 'capacity' => 1,
            'starts_at_utc' => $start, 'ends_at_utc' => $start->addHour(), 'duration_value' => 60,
            'blocked_starts_at_utc' => $start, 'blocked_ends_at_utc' => $start->addHour(), 'scheduling_timezone' => 'UTC',
        ]);
        $contact = OrganizationContact::create(['organization_id' => $organization->getKey(),
            'first_name' => 'Test', 'last_name' => 'Customer', 'email' => 'customer@example.test']);
        $booking = $appointment->bookings()->create([
            'organization_id' => $organization->getKey(), 'appointment_type_id' => $type->getKey(),
            'organization_contact_id' => $contact->getKey(), 'reference' => Str::upper(Str::random(12)),
            'status' => 'cancelled', 'cancelled_at_utc' => now('UTC')->subHour(), 'cancellation_origin' => 'staff',
            'attendee_count' => 1, 'booking_timezone' => 'America/Toronto', 'price_minor' => 0, 'currency' => 'CAD',
            'first_name' => 'Test', 'last_name' => 'Customer', 'email' => $contact->email, 'email_normalized' => $contact->email,
            'manage_token_hash' => random_bytes(32),
        ]);

        return [$booking, $user];
    }
}
