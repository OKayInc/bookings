<section class="alert alert-warning" id="overdue-payments" aria-labelledby="overdue-payments-title">
    <h2 class="h5 mb-1" id="overdue-payments-title">Overdue initial payments ({{ number_format($overduePayments->total()) }})</h2>
    <p class="mb-2">These time slots are still reserved. Review a payment or open the booking reference to cancel manually.</p>
    @inject('money', 'App\Domain\Money\MoneyService')
    <ul class="list-unstyled mb-0">
        @forelse($overduePayments as $paymentBooking)
            @php
                $deadline = $paymentBooking->expires_at_utc->setTimezone($organization->timezone);
                $start = $paymentBooking->starts_at_utc->setTimezone($organization->timezone);
                $amountDue = $paymentBooking->initialOutstandingMinor() ?: $paymentBooking->outstandingMinor();
            @endphp
            <li class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-top py-2 text-break">
                <div>
                    <a class="alert-link" href="{{ route('bookings.show', $paymentBooking) }}">{{ $paymentBooking->reference }}</a>
                    · {{ $paymentBooking->first_name }} {{ $paymentBooking->last_name }}
                    <div class="small">Appointment <time datetime="{{ $start->toIso8601String() }}">{{ $start->format('M j, Y g:i A T') }}</time></div>
                </div>
                <div>
                    <strong>{{ $money->format($amountDue, $paymentBooking->currency) }}</strong>
                    <div class="small">Due <time datetime="{{ $deadline->toIso8601String() }}">{{ $deadline->format('M j, Y g:i A T') }}</time></div>
                </div>
                <a class="btn btn-sm btn-primary" href="{{ route('booking-payment-review.show', $paymentBooking) }}">Review payment<span class="visually-hidden"> for {{ $paymentBooking->reference }}</span></a>
            </li>
        @empty
            <li><a class="alert-link" href="{{ $overduePayments->url(1) }}">Return to the first page of overdue payments</a></li>
        @endforelse
    </ul>
    {{ $overduePayments->links('pagination::simple-bootstrap-5') }}
</section>
