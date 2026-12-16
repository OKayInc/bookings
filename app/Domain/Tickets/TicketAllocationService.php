<?php

namespace App\Domain\Tickets;

use App\Enums\TicketStatus;
use App\Exceptions\BookingRestorationException;
use App\Models\Booking;
use App\Models\BookingHold;
use App\Models\Ticket;
use App\Support\Uuid\UuidBinary;
use Illuminate\Support\Str;
use RuntimeException;

class TicketAllocationService
{
    public function __construct(
        private readonly TicketInventoryService $inventory,
        private readonly TicketSeatPricingService $seatPricing,
    ) {
    }

    /** @param array<int, mixed> $reservedSeats */
    public function createForBooking(Booking $booking, array $reservedSeats = [], ?BookingHold $hold = null): void
    {
        $booking->loadMissing(['appointment', 'attendees']);
        if (! $booking->appointment->ticketing_enabled) {
            return;
        }

        $quantity = $booking->attendees->count();
        $seats = $reservedSeats === []
            ? $this->inventory->reserveForAppointment($booking->appointment, $quantity, $hold)
            : $this->inventory->validateReservation($booking->appointment, $reservedSeats, $quantity, $hold);

        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $tickets = [];
        foreach ($booking->attendees as $position => $attendee) {
            $seat = $seats[$position];
            $tickets[] = [
                'id' => UuidBinary::toBytes((string) Str::uuid7()),
                'organization_id' => $booking->organization_id,
                'appointment_id' => $booking->appointment_id,
                'booking_id' => $booking->getKey(),
                'booking_attendee_id' => $attendee->getKey(),
                'code' => 'AT-'.Str::upper(Str::random(14)),
                'status' => TicketStatus::Reserved->value,
                ...$seat,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($tickets !== []) {
            // The unique code and attendee indexes enforce uniqueness without
            // a SELECT for each ticket. Creation already runs in a transaction.
            Ticket::query()->insert($tickets);
        }
    }

    /** The caller holds the appointment lock and has checked group capacity. */
    public function restoreForBooking(Booking $booking): void
    {
        if (! $booking->appointment->ticketing_enabled) {
            return;
        }

        $tickets = $booking->tickets()->lockForUpdate()->get();
        if ($tickets->count() !== $booking->attendee_count || $tickets->contains(
            fn (Ticket $ticket): bool => $ticket->status !== TicketStatus::Voided
                || $ticket->checked_in_at_utc !== null || $ticket->checked_in_by_person_id !== null
                || $ticket->appointment_id !== $booking->appointment_id,
        )) {
            throw new BookingRestorationException('Only bookings with a complete set of unused, voided tickets can be restored.');
        }

        $booking->setRelation('tickets', $tickets);
        $this->assignSeats($booking, $this->inventory->reserveForRestoration($booking));
        $booking->unsetRelation('tickets');
    }

    /** @param array<int, mixed> $reservedSeats */
    public function reassignForBooking(Booking $booking, array $reservedSeats = [], ?BookingHold $hold = null): void
    {
        $booking->loadMissing(['appointment', 'tickets']);
        if (! $booking->appointment->ticketing_enabled) {
            return;
        }
        if ($booking->tickets->contains(fn (Ticket $ticket): bool => $ticket->status === TicketStatus::CheckedIn)) {
            throw new RuntimeException('A booking with checked-in tickets cannot be rescheduled.');
        }

        $quantity = $booking->tickets->count();
        $seats = $reservedSeats === []
            ? $this->inventory->reserveForAppointment($booking->appointment, $quantity, $hold, $booking)
            : $this->inventory->validateReservation($booking->appointment, $reservedSeats, $quantity, $hold, $booking);
        $currentSeatFees = $booking->tickets->sum(fn (Ticket $ticket): int => (int) $ticket->seat_fee_minor);
        if ($this->seatPricing->total($seats) !== $currentSeatFees) {
            throw new RuntimeException('The proposed event would change the booking seating fee. Choose an event with the same seating fee or cancel and create a new booking.');
        }

        $this->assignSeats($booking, $seats);
    }

    /** @param list<array<string, mixed>> $seats */
    private function assignSeats(Booking $booking, array $seats): void
    {
        foreach ($booking->tickets->values() as $position => $ticket) {
            $ticket->update([
                'appointment_id' => $booking->appointment_id,
                'status' => TicketStatus::Reserved->value,
                'checked_in_at_utc' => null,
                'checked_in_by_person_id' => null,
                ...$seats[$position],
            ]);
        }
    }
}
