@extends('layouts.public')
@section('title', 'Choose an appointment for your coupon')
@section('content')
<div class="page-heading">
    <h1>Use this coupon</h1>
    <p class="muted">{{ $organization->name }} · Choose an eligible appointment to book.</p>
</div>
<div class="grid">
    @foreach($appointmentTypes as $type)
        <article class="card">
            <h2>{{ $type->name }}</h2>
            @if($type->visibility === \App\Enums\AppointmentVisibility::PasswordProtected)
                <p class="muted">This appointment requires its separate access password.</p>
            @endif
            <form method="post" action="{{ route('public.coupons.appointments.choose', [$token, $type]) }}">
                @csrf
                <button class="btn btn-primary" type="submit">Book this appointment</button>
            </form>
        </article>
    @endforeach
</div>
<p class="mt-4"><a class="btn" href="{{ route('public.coupons.view', $token) }}">Back to coupon</a></p>
@endsection
