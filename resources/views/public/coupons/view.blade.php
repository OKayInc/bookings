@extends('layouts.public')
@section('title', 'Gift card / coupon')
@push('head')
<style>
@media print {
    nav, .no-print { display: none !important; }
    main { padding: 0 !important; }
    .coupon-sheet { border: 2px solid #111 !important; box-shadow: none !important; }
}
.coupon-sheet { max-width: 760px; margin: auto; }
.coupon-qr { width: 180px; height: 180px; }
.coupon-information { max-width: 560px; margin: 1.5rem auto 0; }
</style>
@endpush
@section('content')
@php($money = app(\App\Domain\Money\MoneyService::class))
@if(session('message'))
    <div class="alert alert-success no-print">{{ session('message') }}</div>
@endif
@if($errors->has('coupon'))
    <div class="alert alert-danger no-print">{{ $errors->first('coupon') }}</div>
@endif
<div class="text-end mb-3 no-print">
    <button class="btn btn-primary" type="button" onclick="window.print()">Print</button>
</div>
<article class="card coupon-sheet shadow">
    <div class="card-body p-5 text-center">
        <p class="text-uppercase muted">{{ $organization->name }}</p>
        <h1>Gift card / coupon</h1>

        @if($coupon->discount_type === \App\Enums\CouponDiscountType::Fixed)
            <p>Remaining gift card value</p>
            <p class="display-5 fw-bold">{{ $money->format($coupon->remaining_amount_minor, $organization->currency) }}</p>
            @if($coupon->remaining_amount_minor < $coupon->amount_minor)
                <p>Original value: {{ $money->format($coupon->amount_minor, $organization->currency) }}</p>
            @endif
        @else
            <p>Coupon discount</p>
            <p class="display-5 fw-bold">{{ rtrim(rtrim(number_format($coupon->percentage_bps / 100, 2), '0'), '.') }}% off</p>
        @endif

        @if($coupon->recipient_name)
            <p>For <strong>{{ $coupon->recipient_name }}</strong></p>
        @endif
        @if($coupon->message)
            <blockquote>{{ $coupon->message }}</blockquote>
        @endif

        <img class="coupon-qr" src="{{ route('public.coupons.qr', $token) }}" alt="QR code to open this protected coupon page">
        <p>Redemption code</p>
        <p class="h3"><code>{{ $coupon->code }}</code></p>

        <div class="coupon-information text-start">
            <p><strong>Expiration:</strong> {{ $coupon->expires_on ? $coupon->expires_on->format('F j, Y') : 'Never expires' }}</p>
            <p><strong>Eligible appointment types:</strong>
                @if($coupon->applies_to_all)
                    ALL appointment types
                @elseif($coupon->appointmentTypes->isEmpty())
                    None
                @else
                    {{ $coupon->appointmentTypes->pluck('name')->join(', ') }}
                @endif
            </p>
            <p><strong>Status:</strong> {{ $coupon->isExpired() ? 'Expired' : $coupon->status->label() }}</p>
        </div>
        <p class="small">Cannot be cancelled or refunded at buyer request.</p>
    </div>
</article>

<div class="no-print text-center mt-4">
    @if($canUse && $availableTypes->isNotEmpty())
        <form method="post" action="{{ route('public.coupons.use', $token) }}">
            @csrf
            <button class="btn btn-primary" type="submit">Use this coupon</button>
        </form>
        <p class="muted mt-2">Choose an appointment, see your discounted price, and submit only when ready. Viewing a quote does not use the coupon.</p>
    @elseif($canUse)
        <p class="muted">No eligible appointment is currently available for public booking. If you have a private booking link, you can enter your code there instead.</p>
    @else
        <p class="muted">This coupon is not currently available for a new booking.</p>
    @endif
</div>
@endsection
