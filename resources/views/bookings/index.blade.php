@extends('layouts.app')
@section('title', 'Bookings')
@section('content')
<div class="page-heading"><h1>Bookings</h1><p class="muted">Guest bookings for the current organization.</p></div>
<p><a class="btn btn-primary" href="{{ route('booking-payment-review.index') }}">Offline payments and unpaid balances</a></p>
<form method="GET" action="{{ route('bookings.index') }}" class="card p-3 mb-3" role="search" aria-label="Search bookings">
    <input type="hidden" name="sort" value="{{ $sort }}">
    <input type="hidden" name="direction" value="{{ $direction }}">
    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <label for="booking-search" class="form-label">Search bookings</label>
            <input id="booking-search" name="q" type="search" class="form-control" maxlength="200" value="{{ $filters['q'] }}" placeholder="Reference, client name, email, phone or appointment">
        </div>
        <div class="col-12 col-lg-6">
            <label for="booking-type" class="form-label">Appointment type</label>
            <select id="booking-type" name="appointment_type" class="form-select">
                <option value="">All appointment types</option>
                @foreach($appointmentTypes as $type)
                    <option value="{{ $type->uuid }}" @selected(($filters['appointment_type'] ?? '') === $type->uuid)>{{ $type->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
            <label for="booking-status" class="form-label">Booking status</label>
            <select id="booking-status" name="status" class="form-select">
                <option value="">All booking statuses</option>
                @foreach(\App\Enums\BookingStatus::cases() as $status)
                    <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->label() }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
            <label for="booking-payment" class="form-label">Payment status</label>
            <select id="booking-payment" name="payment_status" class="form-select">
                <option value="">All payment statuses</option>
                @foreach(\App\Enums\BookingPaymentStatus::cases() as $paymentStatus)
                    <option value="{{ $paymentStatus->value }}" @selected(($filters['payment_status'] ?? '') === $paymentStatus->value)>{{ $paymentStatus->label() }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
            <label for="booking-from" class="form-label">Appointment date from</label>
            <input id="booking-from" type="date" name="date_from" class="form-control" value="{{ $filters['date_from'] ?? '' }}">
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
            <label for="booking-to" class="form-label">Appointment date to</label>
            <input id="booking-to" type="date" name="date_to" class="form-control" value="{{ $filters['date_to'] ?? '' }}">
        </div>
    </div>
    <p class="muted mt-2 mb-2">Dates and times use {{ $organization->timezone }}. Click a column heading to change the sort order.</p>
    <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit">Search</button>
        <a class="btn btn-outline-secondary" href="{{ route('bookings.index') }}">Clear filters</a>
    </div>
</form>
<p class="muted" role="status">{{ $bookings->total() }} {{ \Illuminate\Support\Str::plural('booking', $bookings->total()) }} found</p>
<div class="card table-scroll">
<table class="table table-hover align-middle">
    <thead><tr>
        @foreach(['reference' => 'Reference', 'appointment' => 'Appointment', 'client' => 'Client', 'date' => 'When', 'status' => 'Status', 'payment' => 'Payment', 'attendees' => 'Attendees'] as $column => $label)
            @php
                $active = $sort === $column;
                $nextDirection = $active ? ($direction === 'asc' ? 'desc' : 'asc') : ($column === 'date' ? 'desc' : 'asc');
                $sortUrl = route('bookings.index', array_merge($filters, ['sort' => $column, 'direction' => $nextDirection]));
            @endphp
            <th scope="col" aria-sort="{{ $active ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                <a class="text-nowrap" href="{{ $sortUrl }}" aria-label="Sort by {{ $label }}, {{ $nextDirection === 'asc' ? 'ascending' : 'descending' }}">
                    {{ $label }} <span aria-hidden="true">{{ $active ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span>
                </a>
            </th>
        @endforeach
    </tr></thead>
    <tbody>
    @forelse($bookings as $booking)
        <tr>
            <td><a href="{{ route('bookings.show', $booking) }}"><strong>{{ $booking->reference }}</strong></a></td>
            <td>{{ $booking->appointmentType->name }}</td>
            <td>{{ $booking->first_name }} {{ $booking->last_name }}<br><span class="muted">{{ $booking->email }}</span></td>
            <td>{{ $booking->appointment->starts_at_utc->setTimezone($organization->timezone)->format('Y-m-d g:i A') }}<br><span class="muted">{{ $organization->timezone }}</span></td>
            <td><span class="badge">{{ $booking->status->label() }}</span> @if($booking->schedule_warning_count > 0)<span class="badge text-bg-warning">Staff warning</span>@endif</td>
            <td><span class="badge">{{ $booking->payment_status->label() }}</span></td>
            <td>{{ $booking->attendee_count }}</td>
        </tr>
    @empty
        <tr><td colspan="7" class="muted">No bookings found. Try changing or clearing the filters.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
{{ $bookings->links() }}
@endsection

