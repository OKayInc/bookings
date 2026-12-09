<?php

namespace App\Models;

use App\Enums\OrganizationPlanTier;
use App\Enums\TaxPriceMode;
use App\Models\Concerns\HasBinaryUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class Organization extends Model
{
    use HasBinaryUuid, HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'timezone',
        'holiday_region',
        'currency',
        'onboarding_completed_at',
        'plan_tier',
        'hide_platform_branding',
        'google_analytics_measurement_id',
        'logo_path',
        'facebook_url',
        'instagram_url',
        'x_url',
        'linkedin_url',
        'tiktok_url',
        'youtube_url',
        'collects_taxes',
        'tax_identifier',
        'tax_price_mode',
    ];

    protected $hidden = ['api_key_hash', 'id'];

    protected $appends = ['uuid', 'logo_url'];

    protected function casts(): array
    {
        return [
            'plan_tier' => OrganizationPlanTier::class,
            'hide_platform_branding' => 'boolean',
            'collects_taxes' => 'boolean',
            'tax_price_mode' => TaxPriceMode::class,
            'onboarding_completed_at' => 'immutable_datetime',
        ];
    }

    public function getLogoUrlAttribute(): ?string
    {
        if (! $this->logo_path) {
            return null;
        }

        $disk = (string) config('organizations.logo_disk', 'public');
        $configuredUrl = config("filesystems.disks.{$disk}.url");

        if (is_string($configuredUrl) && $configuredUrl !== '') {
            return rtrim($configuredUrl, '/').'/'.ltrim($this->logo_path, '/');
        }

        return Storage::disk($disk)->url($this->logo_path);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    public function memberInvitations(): HasMany
    {
        return $this->hasMany(OrganizationMemberInvitation::class);
    }

    public function people(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'organization_memberships')
            ->withPivot(['role', 'status'])
            ->withTimestamps();
    }

    public function resources(): BelongsToMany
    {
        return $this->belongsToMany(Resource::class, 'organization_resources')
            ->withPivot('is_required_by_default', 'enforce_holidays', 'holiday_region')
            ->withTimestamps();
    }

    public function ownedResources(): HasMany
    {
        return $this->hasMany(Resource::class, 'organization_id');
    }


    public function availabilitySchedules(): HasMany
    {
        return $this->hasMany(AvailabilitySchedule::class);
    }

    public function holidays(): HasMany
    {
        return $this->hasMany(OrganizationHoliday::class);
    }

    public function bookingHolds(): HasMany
    {
        return $this->hasMany(BookingHold::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function appointmentTypes(): HasMany
    {
        return $this->hasMany(AppointmentType::class);
    }

    public function galleryPhotos(): HasMany
    {
        return $this->hasMany(GalleryPhoto::class)
            ->whereNull('appointment_type_id')
            ->orderBy('placement')
            ->orderBy('position')
            ->orderBy('created_at');
    }

    public function conferenceSettings(): HasOne
    {
        return $this->hasOne(OrganizationConferenceSetting::class);
    }

    public function paymentSettings(): HasOne
    {
        return $this->hasOne(OrganizationPaymentSetting::class);
    }

    public function paymentRules(): HasMany
    {
        return $this->hasMany(PaymentRule::class)->orderBy('rule_type')->orderBy('pattern_normalized');
    }

    public function planSubscription(): HasOne
    {
        return $this->hasOne(OrganizationPlanSubscription::class);
    }

    public function planAddons(): HasMany
    {
        return $this->hasMany(OrganizationPlanAddon::class);
    }

    public function planGrants(): HasMany
    {
        return $this->hasMany(OrganizationPlanGrant::class);
    }

    public function planUsageMonths(): HasMany
    {
        return $this->hasMany(PlanUsageMonth::class);
    }

    public function planAuditEvents(): HasMany
    {
        return $this->hasMany(PlanAuditEvent::class);
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function paymentRefunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    public function couponOffers(): HasMany
    {
        return $this->hasMany(CouponOffer::class);
    }

    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class);
    }

    public function reusableQuestions(): HasMany
    {
        return $this->hasMany(ReusableQuestion::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(OrganizationAddress::class)->orderBy('label')->orderBy('id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(OrganizationContact::class);
    }

    public function customerReputationSetting(): HasOne
    {
        return $this->hasOne(CustomerReputationSetting::class);
    }

    public function customerAccessEntries(): HasMany
    {
        return $this->hasMany(CustomerAccessEntry::class);
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(OrganizationTax::class)->orderBy('position')->orderBy('name');
    }
}
