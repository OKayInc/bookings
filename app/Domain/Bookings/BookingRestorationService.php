<?php

namespace App\Domain\Bookings;

use App\Domain\Availability\AvailabilityService;
use App\Domain\Calendars\CalendarSyncService;
use App\Domain\Tickets\TicketAllocationService;
use App\Enums\AppointmentStatus;
use App\Enums\BookingStatus;
use App\Enums\PaymentRefundStatus;
use App\Exceptions\BookingRestorationException;
use App\Models\Booking;
use App\Models\Person;
use App\Notifications\BookingStatusChangedEmail;
use App\Notifications\VerifyBookingEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class BookingRestorationService
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly BookingWorkflowService $workflow,
        private readonly TicketAllocationService $tickets,
        private readonly CalendarSyncService $calendarSync,
    ) {}

    public function restore(Booking $booking, Person $actor): Booking
    {
        return DB::transaction(function () use ($booking, $actor): Booking {
            $locked = Booking::query()->whereKey($booking->getKey())
                ->where('organization_id', $booking->organization_id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== BookingStatus::Cancelled) {
                throw new BookingRestorationException('Only a cancelled booking can be restored.');
            }

            // Serialize with new holds before reading availability. A shared session
            // that survived cancellation already owns its resource allocation.
            $type = $locked->appointmentType()->where('organization_id', $locked->organization_id)
                ->lockForUpdate()->firstOrFail();
            $appointment = $locked->appointment()->where('organization_id', $locked->organization_id)
                ->where('appointment_type_id', $type->getKey())->lockForUpdate()->firstOrFail();
            $appointment->setRelation('appointmentType', $type);
            $locked->setRelation('appointment', $appointment)->setRelation('appointmentType', $type);

            if ($appointment->status === AppointmentStatus::Cancelled) {
                app(\App\Domain\Staffing\StaffingService::class)->assertCanRestore($appointment);
                $this->availability->assertCanReopen($appointment);
            }
            if ($locked->attendee_count > $appointment->remainingCapacity()) {
                throw new BookingRestorationException('There are no longer enough places available at the original time.');
            }
            if ($locked->refunds()->where('status', PaymentRefundStatus::Pending->value)->exists()) {
                throw new BookingRestorationException('A refund is still pending. Review it before restoring this booking.');
            }

            $cancellation = [
                'cancelled_at_utc' => $locked->cancelled_at_utc?->toIso8601String(),
                'cancellation_origin' => $locked->cancellation_origin,
                'cancellation_reason' => $locked->cancellation_reason,
            ];

            $this->tickets->restoreForBooking($locked);
            if ($appointment->status === AppointmentStatus::Cancelled) {
                $appointment->update(['status' => AppointmentStatus::Scheduled]);
            }
            $status = $this->workflow->resumeAfterCancellation($locked);
            $locked->paymentActions()->create([
                'organization_id' => $locked->organization_id,
                'actor_person_id' => $actor->getKey(),
                'action' => 'booking_restored',
                'idempotency_key' => (string) Str::uuid(),
                'metadata' => $cancellation + ['restored_status' => $status->value],
            ]);

            $this->calendarSync->safeSyncAppointment($appointment);
            if ($status === BookingStatus::PendingEmailVerification) {
                $token = Str::random(64);
                $locked->update([
                    'email_verification_token_hash' => hash('sha256', $token, true),
                    'email_verification_expires_at_utc' => $locked->expires_at_utc,
                ]);
                $notice = new VerifyBookingEmail($locked, $token);
            } else {
                $notice = new BookingStatusChangedEmail($locked,
                    'Your booking has been restored for the original time. You can use your existing booking link to review it.');
            }
            Notification::route('mail', $locked->email)->notify($notice);

            return $locked;
        }, 3);
    }
}
