<?php

namespace App\Domain\Staffing;

use App\Domain\Availability\AvailabilityInterval;
use App\Domain\Availability\AvailabilityScheduleService;
use App\Domain\Availability\AvailabilityService;
use App\Domain\Availability\OrganizationHolidayService;
use App\Domain\Availability\ResourceHolidayService;
use App\Domain\Calendars\CalendarAvailabilityService;
use App\Enums\AppointmentStatus;
use App\Enums\BookingHoldStatus;
use App\Exceptions\StaffingUnavailableException;
use App\Models\Appointment;
use App\Models\BookingHold;
use App\Models\Resource;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Checks a new staffing allocation against the appointment's saved time and buffers. */
class StaffingAvailabilityService
{
    public function __construct(
        private readonly AvailabilityScheduleService $schedules,
        private readonly AvailabilityService $availability,
        private readonly OrganizationHolidayService $holidays,
        private readonly CalendarAvailabilityService $calendars,
    ) {}

    /**
     * The caller locks the appointment before calling this method. Acquire all
     * resource aliases in the same order as the ordinary booking-hold allocator.
     * That allocator must obtain one of these locks before reserving this person.
     */
    public function lockResource(Resource $resource): Resource
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Staffing resources must be locked inside a transaction.');
        }

        $current = $resource;
        $aliases = Resource::query()
            ->where(function ($query) use ($current): void {
                $query->whereKey($current->getKey());
                if ($current->person_id !== null) {
                    $query->orWhere('person_id', $current->person_id);
                }
            })
            ->orderBy('id')->lockForUpdate()->get();
        $locked = $aliases->first(fn (Resource $candidate): bool => $candidate->is($current));

        // A person reassignment between the initial read and the locking read
        // requires a fresh transaction, not an allocation using incomplete locks.
        if ($locked === null || $locked->person_id !== $current->person_id) {
            throw new StaffingUnavailableException('This resource changed. Please try the invitation again.');
        }

        return $locked->load('person');
    }

    /** Shared resources remain eligible without joining the receiving organization. */
    public function assertEligible(Resource $resource, Appointment $appointment): void
    {
        $current = Resource::query()->with('person')
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->sharedLock())
            ->find($resource->getKey());
        if ($current === null || ! $current->is_active || $current->type !== 'person'
            || $current->person === null || blank($current->person->primary_email)) {
            throw new StaffingUnavailableException('This person resource is inactive or has no invitation email address.');
        }
        $access = DB::table('organization_resources')
            ->where('organization_id', $appointment->organization_id)
            ->where('resource_id', $current->getKey())
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->sharedLock())
            ->first();
        if ($access === null) {
            throw new StaffingUnavailableException('This resource is no longer available to this organization.');
        }
    }

    /** The caller must hold the appointment and resource locks before allocating. */
    public function assertAvailable(Resource $resource, Appointment $appointment): void
    {
        $this->assertEligible($resource, $appointment);
        $current = Resource::query()->with('person')
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->sharedLock())
            ->findOrFail($resource->getKey());
        $type = $appointment->appointmentType()->with('organization')->firstOrFail();
        $organization = $type->organization;
        $start = $appointment->starts_at_utc->utc();
        $end = $appointment->ends_at_utc->utc();
        $blocked = new AvailabilityInterval(
            $appointment->blocked_starts_at_utc->utc(),
            $appointment->blocked_ends_at_utc->utc(),
        );

        // Resolve schedules and holiday settings again. A long-lived scheduler
        // must not reuse an earlier candidate's cached organization settings.
        $schedule = $this->schedules->effectiveForResource($organization, $current);
        if ($schedule === null || ! $schedule->is_active
            || ! collect($this->availability->scheduleIntervals($schedule, $start, $end))->contains(
                fn (AvailabilityInterval $window): bool => $window->start->lte($start) && $window->end->gte($end),
            )
            || $this->holidays->isClosed($organization, $start, $end)
            || app(ResourceHolidayService::class)->isClosed($current, $organization, $start, $end)) {
            throw new StaffingUnavailableException('This person is unavailable for the appointment schedule or holidays.');
        }

        $aliasIds = Resource::query()->where('person_id', $current->person_id)
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->sharedLock())
            ->pluck('id')->all();
        $holds = BookingHold::query()
            ->where('status', BookingHoldStatus::Active->value)
            ->where('expires_at_utc', '>', now('UTC'));
        $appointments = Appointment::query()
            ->where('status', AppointmentStatus::Scheduled->value)
            ->where('id', '!=', $appointment->getKey());
        // Locking reads see commits that completed while waiting for the resource
        // lock, even if the caller's transaction already established a repeatable
        // read snapshot. The target appointment is deliberately excluded.
        foreach ([$holds, $appointments] as $allocations) {
            $table = $allocations->getModel()->getTable();
            $isHold = $allocations->getModel() instanceof BookingHold;
            $pivot = $isHold ? 'booking_hold_resources' : 'appointment_resources';
            $foreignKey = $isHold ? 'booking_hold_id' : 'appointment_id';
            if ($allocations
                ->join($pivot, $pivot.'.'.$foreignKey, '=', $table.'.id')
                ->where('blocked_starts_at_utc', '<', $blocked->end->format('Y-m-d H:i:s.u'))
                ->where('blocked_ends_at_utc', '>', $blocked->start->format('Y-m-d H:i:s.u'))
                ->whereIn($pivot.'.resource_id', $aliasIds)
                ->sharedLock()->first([$table.'.id']) !== null) {
                throw new StaffingUnavailableException('This person is already booked or held during the appointment.');
            }
        }

        // No resource-browsing cache is used. Unassigned group members use their
        // existing calendar defaults; this lookup does not add a type assignment.
        foreach ($this->calendars->forResource($current, $type, $blocked->start, $blocked->end, true) as $busy) {
            if ($blocked->overlaps($busy)) {
                throw new StaffingUnavailableException('This person is unavailable in a connected calendar, or the calendar could not be checked.');
            }
        }
    }

    /** Infrastructure failures are not converted into ordinary unavailability. */
    public function isAvailable(Resource $resource, Appointment $appointment): bool
    {
        try {
            $this->assertAvailable($resource, $appointment);

            return true;
        } catch (StaffingUnavailableException) {
            return false;
        }
    }
}
