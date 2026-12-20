<?php

namespace App\Domain\Coupons;

use App\Enums\AppointmentVisibility;
use App\Enums\CouponDiscountType;
use App\Enums\CouponStatus;
use App\Models\AppointmentType;
use App\Models\BookingHold;
use App\Models\Coupon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

class CouponBookingIntentService
{
    private const INTENT_KEY = 'coupon_booking_intent';

    public function canUse(Coupon $coupon): bool
    {
        $coupon->loadMissing('organization');

        return $coupon->status === CouponStatus::Active
            && ! $coupon->isExpired()
            && ($coupon->discount_type === CouponDiscountType::Fixed
                ? (int) $coupon->remaining_amount_minor > 0
                : (int) $coupon->percentage_bps > 0);
    }

    /** @return Collection<int, AppointmentType> */
    public function eligibleAppointmentTypes(Coupon $coupon): Collection
    {
        $coupon->loadMissing(['organization', 'appointmentTypes']);

        return $coupon->organization->appointmentTypes()
            ->where('is_active', true)
            ->whereIn('visibility', [
                AppointmentVisibility::Public->value,
                AppointmentVisibility::PasswordProtected->value,
            ])
            ->when(! $coupon->applies_to_all, fn ($query) => $query->whereIn('id', $coupon->appointmentTypes->modelKeys()))
            ->orderBy('name')
            ->get();
    }

    public function select(Request $request, Coupon $coupon, AppointmentType $type): void
    {
        $request->session()->put(self::INTENT_KEY, [
            'coupon_uuid' => $coupon->uuid,
            'appointment_type_uuid' => $type->uuid,
        ]);
    }

    /** Bind only the selected appointment's new hold; never mark the coupon as redeemed. */
    public function attachToHold(Request $request, AppointmentType $type, string $holdToken): void
    {
        $intent = $request->session()->pull(self::INTENT_KEY);
        if (! is_array($intent)
            || ! is_string($intent['coupon_uuid'] ?? null)
            || ($intent['appointment_type_uuid'] ?? null) !== $type->uuid) {
            return;
        }

        $coupon = Coupon::query()->whereUuid($intent['coupon_uuid'])
            ->with(['organization', 'appointmentTypes'])->first();

        if ($coupon !== null && $this->canUse($coupon) && $this->appliesTo($coupon, $type)) {
            $request->session()->put($this->holdKey($holdToken), $coupon->uuid);
        }
    }

    public function codeForHold(Request $request, BookingHold $hold, string $holdToken): ?string
    {
        $uuid = $request->session()->get($this->holdKey($holdToken));
        if (! is_string($uuid)) {
            return null;
        }

        $coupon = Coupon::query()->whereUuid($uuid)
            ->with(['organization', 'appointmentTypes'])->first();

        if ($coupon === null || ! $this->canUse($coupon) || ! $this->appliesTo($coupon, $hold->appointmentType)) {
            return null;
        }

        return $coupon->code;
    }

    public function clearHold(Request $request, string $holdToken): void
    {
        $request->session()->forget($this->holdKey($holdToken));
    }

    private function appliesTo(Coupon $coupon, AppointmentType $type): bool
    {
        return $coupon->organization_id === $type->organization_id
            && ($coupon->applies_to_all
                || $coupon->appointmentTypes->contains(fn (AppointmentType $candidate): bool => $candidate->is($type)));
    }

    private function holdKey(string $token): string
    {
        return 'coupon_booking_holds.'.hash('sha256', $token);
    }
}
