<?php

namespace App\Models;

use App\Models\Concerns\HasBinaryUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Resource extends Model
{
    use HasBinaryUuid, HasFactory;

    protected $fillable = [
        'organization_id',
        'person_id',
        'responsible_user_id',
        'type',
        'inventory_quantity',
        'quantity_enabled',
        'deposit_amount_minor',
        'name',
        'timezone',
        'is_active',
        'is_required_by_default',
    ];

    protected $hidden = ['id', 'responsible_user_id'];

    protected $appends = ['uuid'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_required_by_default' => 'boolean',
            'inventory_quantity' => 'integer',
            'quantity_enabled' => 'boolean',
            'deposit_amount_minor' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Resource $resource): void {
            if (($resource->type ?? 'person') === 'person') {
                $resource->responsible_user_id = null;
                $resource->deposit_amount_minor = 0;

                return;
            }

            $resource->person_id = null;
            $resource->timezone = null;
        });

        static::saved(function (Resource $resource): void {
            if ($resource->type === 'person') {
                $resource->conditionalRequirementRules()->newPivotStatement()
                    ->where('resource_id', $resource->getKey())
                    ->update(['deposit_amount_minor' => 0]);

                return;
            }

            $resource->organizations()->newPivotStatement()
                ->where('resource_id', $resource->getKey())
                ->update([
                    'enforce_holidays' => false,
                    'holiday_region' => null,
                    'updated_at' => now(),
                ]);
        });

        static::created(function (Resource $resource): void {
            if ($resource->organization_id === null) {
                return;
            }

            // Reload database defaults before mirroring organization-specific settings.
            // A freshly-created model may not contain values supplied by MariaDB defaults.
            $resource->refresh();

            $resource->organizations()->syncWithoutDetaching([
                $resource->organization_id => [
                    'is_required_by_default' => (bool) $resource->is_required_by_default,
                ],
            ]);
        });
    }

    /** Owning organization. Shared access is exposed through organizations(). */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_resources')
            ->withPivot('is_required_by_default', 'enforce_holidays', 'holiday_region')
            ->withTimestamps();
    }

    public function isAvailableToOrganization(Organization $organization): bool
    {
        return $this->organizations()->whereKey($organization->getKey())->exists();
    }

    public function defaultRequiredForOrganization(Organization $organization): bool
    {
        // Catalogue/checklist reads can batch-load the organization-specific pivot.
        // Reservation transactions always read the current setting from SQL.
        if (DB::transactionLevel() === 0 && $this->relationLoaded('organizations')) {
            $loaded = $this->organizations->firstWhere('id', $organization->getKey());
            if ($loaded !== null) {
                return (bool) $loaded->pivot->is_required_by_default;
            }
        }

        $shared = $this->organizations()->whereKey($organization->getKey())->first();

        return (bool) ($shared?->pivot?->is_required_by_default ?? $this->is_required_by_default);
    }

    public function holidaySettingsForOrganization(Organization $organization): array
    {
        if ($this->type !== 'person') {
            return ['enforce' => false, 'region' => null];
        }

        $shared = null;
        if (DB::transactionLevel() === 0 && $this->relationLoaded('organizations')) {
            $shared = $this->organizations->first(
                fn (Organization $candidate): bool => hash_equals(
                    (string) $candidate->getKey(),
                    (string) $organization->getKey(),
                ),
            );
        }
        $shared ??= $this->organizations()->whereKey($organization->getKey())->first();

        return [
            'enforce' => (bool) ($shared?->pivot?->enforce_holidays ?? false),
            'region' => $shared?->pivot?->holiday_region,
        ];
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function availabilitySchedules(): HasMany
    {
        return $this->hasMany(AvailabilitySchedule::class, 'scope_id', 'id')
            ->where('scope_type', \App\Enums\AvailabilityScope::Resource->value);
    }

    public function bookingHolds(): BelongsToMany
    {
        return $this->belongsToMany(BookingHold::class, 'booking_hold_resources', 'resource_id', 'booking_hold_id')
            ->withPivot('is_required', 'replacement_group', 'quantity_reserved');
    }

    public function appointmentTypes(): BelongsToMany
    {
        return $this->belongsToMany(AppointmentType::class, 'appointment_type_resources')
            ->withPivot(
                'is_required',
                'requirement_mode',
                'replacement_group',
                'quantity_required',
                'equipment_pricing_mode',
                'equipment_unit_price_minor',
                'equipment_fixed_price_minor',
                'equipment_bundle_prices',
            )
            ->withTimestamps();
    }

    public function appointments(): BelongsToMany
    {
        return $this->belongsToMany(Appointment::class, 'appointment_resources')
            ->withPivot('is_required', 'replacement_group', 'quantity_reserved');
    }

    public function calendarConnections(): HasMany
    {
        return $this->hasMany(CalendarConnection::class);
    }

    public function confirmations(): HasMany
    {
        return $this->hasMany(ResourceConfirmation::class);
    }

    public function staffingInvitations(): HasMany
    {
        return $this->hasMany(StaffingInvitation::class);
    }

    public function conditionalRequirementRules(): BelongsToMany
    {
        return $this->belongsToMany(
            AppointmentQuestionResourceRule::class,
            'appointment_question_resource_rule_resources',
            'resource_id',
            'resource_rule_id',
        )->withPivot('deposit_amount_minor');
    }

    public function bookingDeposits(): HasMany
    {
        return $this->hasMany(BookingResourceDeposit::class);
    }

    public function usesQuantityInventory(): bool
    {
        return $this->type === 'equipment' && (bool) $this->quantity_enabled;
    }
}
