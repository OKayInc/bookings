<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Enums\BookingHoldStatus;
use App\Enums\BookingStatus;
use App\Enums\ConferenceProvider;
use App\Enums\TicketSeatingScheme;
use App\Enums\LocationDisclosureMode;
use App\Models\Concerns\HasBinaryUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Appointment extends Model
{
    use HasBinaryUuid, HasFactory;

    protected $fillable = [
        'organization_id', 'appointment_type_id', 'starts_at_utc', 'ends_at_utc',
        'blocked_starts_at_utc', 'blocked_ends_at_utc', 'scheduling_timezone',
        'duration_value', 'capacity', 'status', 'staffing_snapshotted_at_utc',
        'ticketing_enabled',
        'event_occurrence_id', 'private_event_enabled', 'event_location', 'default_address_snapshot', 'location_disclosure_mode',
        'location_disclosure_hours', 'show_starts_at_utc', 'show_ends_at_utc',
        'ticket_seating_scheme', 'ticket_seat_optional', 'ticket_seat_blocks',
        'meeting_provider', 'meeting_external_id', 'meeting_join_url', 'meeting_host_url',
        'meeting_status', 'meeting_error',
    ];

    protected $hidden = ['event_occurrence_id', 'id', 'organization_id', 'appointment_type_id', 'event_location', 'default_address_snapshot', 'meeting_join_url', 'meeting_host_url'];
    protected $appends = ['uuid'];

    protected function casts(): array
    {
        return [
            'staffing_snapshotted_at_utc' => 'immutable_datetime',
            'starts_at_utc' => 'immutable_datetime',
            'ends_at_utc' => 'immutable_datetime',
            'blocked_starts_at_utc' => 'immutable_datetime',
            'blocked_ends_at_utc' => 'immutable_datetime',
            'duration_value' => 'integer',
            'capacity' => 'integer',
            'ticketing_enabled' => 'boolean',
            'private_event_enabled' => 'boolean',
            'location_disclosure_mode' => LocationDisclosureMode::class,
            'location_disclosure_hours' => 'integer',
            'show_starts_at_utc' => 'immutable_datetime',
            'show_ends_at_utc' => 'immutable_datetime',
            'ticket_seating_scheme' => TicketSeatingScheme::class,
            'ticket_seat_optional' => 'boolean',
            'ticket_seat_blocks' => 'array',
            'status' => AppointmentStatus::class,
            'meeting_provider' => ConferenceProvider::class,
            'meeting_join_url' => 'encrypted',
            'meeting_host_url' => 'encrypted',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function eventOccurrence(): BelongsTo
    {
        return $this->belongsTo(EventOccurrence::class);
    }

    public function appointmentType(): BelongsTo
    {
        return $this->belongsTo(AppointmentType::class);
    }

    public function newEloquentBuilder($query): \App\Domain\Availability\AllocationMutationBuilder
    {
        return new \App\Domain\Availability\AllocationMutationBuilder($query);
    }

    public function resources(): BelongsToMany
    {
        return $this->belongsToMany(Resource::class, 'appointment_resources')
            ->using(AvailabilityAllocationPivot::class)
            ->withPivot('is_required', 'replacement_group', 'quantity_reserved', 'responsible_user_id');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function staffingRequests(): HasMany
    {
        return $this->hasMany(StaffingRequest::class);
    }

    /** Call under the appointment lock before allocating places. */
    public function remainingCapacity(): int
    {
        $booked = $this->bookings()
            ->whereNotIn('status', [BookingStatus::Cancelled->value, BookingStatus::Declined->value])
            ->sum('attendee_count');
        $held = $this->bookingHolds()
            ->where('status', BookingHoldStatus::Active->value)
            ->where('expires_at_utc', '>', now('UTC'))
            ->sum('attendee_count');

        return max(0, $this->capacity - (int) $booked - (int) $held);
    }

    public function resourceConfirmations(): HasMany
    {
        return $this->hasMany(ResourceConfirmation::class);
    }

    public function bookingHolds(): HasMany
    {
        return $this->hasMany(BookingHold::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function externalEvents(): HasMany
    {
        return $this->hasMany(AppointmentExternalEvent::class);
    }
}
