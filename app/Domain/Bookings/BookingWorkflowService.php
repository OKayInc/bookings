<?php

namespace App\Domain\Bookings;

use App\Domain\Money\MoneyService;
use App\Enums\BookingStatus;
use App\Enums\ContractReviewStatus;
use App\Enums\EmailVerificationMode;
use App\Enums\EventAdmissionApprovalStatus;
use App\Exceptions\BookingRestorationException;
use App\Models\Booking;
use App\Notifications\BookingStatusChangedEmail;
use App\Domain\Tickets\TicketLifecycleService;
use App\Domain\Tickets\EventLocationDisclosureService;
use Illuminate\Support\Facades\Notification;

class BookingWorkflowService
{
    public function __construct(
        private readonly ResourceConfirmationService $confirmations,
        private readonly AppointmentLifecycleService $lifecycle,
        private readonly TicketLifecycleService $tickets,
        private readonly EventLocationDisclosureService $locations,
    ) {
    }

    public function statusFor(Booking $booking): BookingStatus
    {
        $booking->loadMissing(['appointmentType', 'contractSubmissions', 'resourceConfirmations', 'eventAdmissionApprovals']);
        $type = $booking->appointmentType;

        if ($booking->requires_event_approval
            && $booking->eventAdmissionApprovals->contains(fn ($approval) => $approval->status === EventAdmissionApprovalStatus::Declined)) {
            return BookingStatus::Declined;
        }

        if ($type->email_verification_mode !== EmailVerificationMode::None && $booking->email_verified_at === null) {
            return BookingStatus::PendingEmailVerification;
        }

        if ($booking->contract_template_id !== null) {
            $latest = $booking->contractSubmissions->sortByDesc('submitted_at_utc')->first();
            if ($latest === null || $latest->status !== ContractReviewStatus::Approved) {
                return BookingStatus::PendingContractReview;
            }
        }

        if ($booking->requires_event_approval) {
            if (! $booking->eventAdmissionApprovals->contains(fn ($approval) => $approval->status === EventAdmissionApprovalStatus::Accepted)) {
                return BookingStatus::PendingEventApproval;
            }
        }

        if ($booking->requires_resource_confirmation || $booking->resourceConfirmations->isNotEmpty()) {
            if ($this->confirmations->hasRequiredDecline($booking)) {
                return BookingStatus::Declined;
            }
            if ($this->confirmations->hasRequiredPending($booking)) {
                return BookingStatus::PendingStaffConfirmation;
            }
        }

        // The snapshotted minimum applies even when legacy confirmations are disabled.
        // Exhausting invitations leaves the booking awaiting staff, never auto-declines it.
        if (app(\App\Domain\Staffing\StaffingService::class)->hasRequiredPending($booking)) {
            return BookingStatus::PendingStaffConfirmation;
        }

        if ($this->initialOutstandingMinor($booking) > 0) {
            return BookingStatus::PendingPayment;
        }

        return BookingStatus::Confirmed;
    }

    public function refreshStatus(Booking $booking): BookingStatus
    {
        if (in_array($booking->status, [BookingStatus::Cancelled, BookingStatus::Declined], true)) {
            return $booking->status;
        }

        return $this->applyStatus($booking);
    }

    /** Called only after the restoration transaction has secured the original appointment. */
    public function resumeAfterCancellation(Booking $booking): BookingStatus
    {
        if ($booking->status !== BookingStatus::Cancelled) {
            throw new BookingRestorationException('Only a cancelled booking can be restored.');
        }

        $booking->forceFill([
            'cancelled_at_utc' => null,
            'cancellation_origin' => null,
            'cancellation_reason' => null,
            'payment_expiry_notified_at_utc' => null,
            'expires_at_utc' => null,
            'email_verification_token_hash' => null,
            'email_verification_expires_at_utc' => null,
        ]);

        return $this->applyStatus($booking);
    }

    private function applyStatus(Booking $booking): BookingStatus
    {
        $booking->loadMissing(['appointmentType', 'contractSubmissions', 'appointment.resources.person']);
        $type = $booking->appointmentType;

        $prerequisitesReady = ! ($type->email_verification_mode !== EmailVerificationMode::None && $booking->email_verified_at === null);
        if ($prerequisitesReady && $booking->contract_template_id !== null) {
            $latest = $booking->contractSubmissions->sortByDesc('submitted_at_utc')->first();
            $prerequisitesReady = $latest !== null && $latest->status === ContractReviewStatus::Approved;
        }
        if ($prerequisitesReady && $booking->requires_event_approval) {
            $booking->loadMissing('eventAdmissionApprovals');
            $prerequisitesReady = $booking->eventAdmissionApprovals
                ->contains(fn ($approval) => $approval->status === EventAdmissionApprovalStatus::Accepted);
        }

        if ($prerequisitesReady) {
            app(\App\Domain\Staffing\StaffingService::class)->activateForBooking($booking);
        }

        if ($prerequisitesReady && ($booking->requires_resource_confirmation
            || $booking->appointment->resources->contains(fn ($resource) => $resource->pivot->responsible_user_id !== null))) {
            $this->confirmations->ensureForBooking($booking);
            $booking->unsetRelation('resourceConfirmations');
        }

        $previous = $booking->status;
        $status = $this->statusFor($booking);
        if ($previous === BookingStatus::Cancelled && $status === BookingStatus::Declined) {
            throw new BookingRestorationException('A required approval was declined. This booking cannot be restored.');
        }

        $booking->update([
            'status' => $status->value,
            'expires_at_utc' => match ($status) {
                BookingStatus::PendingEmailVerification => $booking->expires_at_utc
                    ?: now('UTC')->addHours((int) config('booking.email_verification_ttl_hours', 24)),
                BookingStatus::PendingPayment => $this->paymentDeadline($booking),
                default => null,
            },
        ]);

        $this->tickets->sync($booking);

        // Restoration sends a single update, including when payment or approval is still pending.
        if ($previous === BookingStatus::Cancelled) {
            if ($status === BookingStatus::Confirmed) {
                $this->locations->notifyIfDue($booking);
            }
            return $status;
        }

        if ($status !== $previous && in_array($status, [BookingStatus::Confirmed, BookingStatus::Declined], true)) {
            $fresh = $booking->fresh(['appointmentType', 'appointment']);
            Notification::route('mail', $fresh->email)->notify(new BookingStatusChangedEmail(
                $fresh,
                $status === BookingStatus::Confirmed
                    ? ($previous === BookingStatus::PendingPayment
                        ? 'Your initial payment was received and your booking is confirmed.'
                        : 'All booking prerequisites are complete and your booking is confirmed.')
                    : ($booking->requires_event_approval
                        ? 'The event coordinator declined your admission request.'
                        : 'A required staff resource or replacement group declined your booking.'),
            ));
            if ($status === BookingStatus::Confirmed) {
                $this->locations->notifyIfDue($fresh);
            }
        } elseif ($previous === BookingStatus::PendingStaffConfirmation && $status === BookingStatus::PendingPayment) {
            // Staff availability is worth notifying even when payment still blocks final confirmation.
            // Use the same outstanding amount as statusFor(), including legacy payment snapshots.
            $fresh = $booking->fresh(['appointmentType', 'appointment']);
            $amount = app(MoneyService::class)->format($this->initialOutstandingMinor($fresh), $fresh->currency);
            Notification::route('mail', $fresh->email)->notify(new BookingStatusChangedEmail(
                $fresh,
                'All required people have confirmed availability for your appointment. '
                    ."Please don't forget the initial {$amount} deposit/payment. "
                    .'This is the amount still outstanding. Your booking is awaiting payment. '
                    .'Use your private booking-management link previously emailed to you to review payment options.',
            ));
        }

        if ($status === BookingStatus::Declined) {
            $this->lifecycle->cancelIfOrphaned($booking->appointment);
        }

        return $status;
    }

    private function initialOutstandingMinor(Booking $booking): int
    {
        if ((int) $booking->initial_payment_due_minor === 0
            && (int) $booking->price_minor > 0
            && ! $booking->payment_exempt) {
            // Compatibility for bookings created before the initial-payment snapshot existed.
            return $booking->outstandingMinor();
        }

        return $booking->initialOutstandingMinor();
    }

    private function paymentDeadline(Booking $booking): ?\DateTimeInterface
    {
        if ($booking->offline_payment_selected_at_utc !== null) {
            if ($booking->netPaidMinor() > 0) {
                return null;
            }
            if ($booking->offline_payment_deadline_at_utc !== null) {
                return $booking->offline_payment_deadline_at_utc;
            }
        }
        if ($booking->status === BookingStatus::PendingPayment && $booking->expires_at_utc !== null) {
            return $booking->expires_at_utc;
        }
        // The old timeout job cleared the online payment deadline. Keep it overdue on restore.
        if ($booking->getRawOriginal('cancellation_origin') === 'payment_timeout') {
            return $booking->getOriginal('cancelled_at_utc') ?? now('UTC');
        }

        return now('UTC')->addMinutes(max(15, (int) config('payments.booking_payment_window_minutes', 60)));
    }
}
