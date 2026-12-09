<?php

namespace App\Domain\Appointments;

use App\Enums\QuestionType;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Booking;
use Illuminate\Support\Collection;

class AppointmentLocationService
{
    /** Capture the address, not just its ID, so edits cannot move existing bookings. */
    public function defaultSnapshot(AppointmentType $type): string
    {
        if ($type->is_online || $type->default_address_id === null) {
            return '';
        }

        $address = $type->defaultAddress()
            ->where('organization_id', $type->organization_id)
            ->first();

        return trim((string) $address?->formatted_address);
    }

    /**
     * Use the booked meeting/venue first. Otherwise the first applicable
     * address answer (questionnaire order) takes priority over the default.
     *
     * @param Collection<int, Booking> $bookings Non-cancelled/non-declined bookings.
     */
    public function calendarLocation(Appointment $appointment, Collection $bookings): string
    {
        if ($appointment->meeting_status === 'ready' && filled($appointment->meeting_join_url)) {
            return trim($appointment->meeting_join_url);
        }

        $type = $appointment->appointmentType;
        $venue = trim((string) $appointment->event_location);

        // A newly booked appointment has a meeting-provider snapshot, even
        // if its type is subsequently changed between online and physical.
        if ($appointment->meeting_provider !== null
            || ($appointment->default_address_snapshot === null && $type->is_online)) {
            // A custom ticketed online event may already have a meeting URL.
            return preg_match('~^https?://~i', $venue) ? $venue : '';
        }

        if ($venue !== '') {
            return $venue;
        }

        // Legacy appointments can acquire the newly configured default on
        // reconciliation. New appointments keep their booking-time snapshot.
        $default = $appointment->default_address_snapshot ?? $this->defaultSnapshot($type);

        if ($bookings->isEmpty()) {
            return $default;
        }

        // A conditional address question that was hidden at booking time
        // has no saved answer. A blank first address must not turn a second
        // (e.g. billing) address into the appointment location.
        $locations = $bookings->map(fn (Booking $booking): string =>
            $this->firstAddress($booking) ?? $default
        )->uniqueStrict()->values();

        // Never assign one person's location to a group of clients who
        // supplied different addresses or whose location is unknown.
        return $locations->count() === 1 ? $locations->first() : '';
    }

    private function firstAddress(Booking $booking): ?string
    {
        $first = $booking->answers
            ->where('question_type', QuestionType::Address->value)
            ->sortBy([['position', 'asc'], ['question_uuid_snapshot', 'asc']])
            ->first();

        if ($first === null) {
            return null;
        }

        foreach ([data_get($first->normalized_json, 'formatted_address'), data_get($first->value_json, 'value')] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
