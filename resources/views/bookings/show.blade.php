@extends('layouts.app')
@section('title', 'Booking '.$booking->reference)
@section('content')
<div class="page-heading"><h1>Booking {{ $booking->reference }}</h1><p><span class="badge">{{ $booking->status->label() }}</span> · {{ $booking->appointmentType->name }}</p></div>

@if($canManage && $booking->status === \App\Enums\BookingStatus::Cancelled)
    @php $pendingRefunds = $booking->refunds->where('status', \App\Enums\PaymentRefundStatus::Pending); @endphp
    <section class="card" aria-labelledby="restore-title">
        <div class="d-flex flex-column flex-md-row gap-3 align-items-md-center justify-content-between">
            <div class="text-break">
                <h2 class="h5" id="restore-title">Restore cancelled booking</h2>
                @if($booking->cancellation_reason)
                    <p class="text-body-secondary mb-2">{{ $booking->cancellation_reason }}</p>
                @endif
                @if($pendingRefunds->isNotEmpty())
                    @php $reviewUrl = $pendingRefunds->contains('provider', \App\Enums\PaymentProvider::Offline) ? route('booking-payment-review.show', $booking) : '#booking-refunds'; @endphp
                    <p class="mb-0">A refund is pending. <a href="{{ $reviewUrl }}">Review the refund</a> before restoring this booking.</p>
                @else
                    <p class="mb-1">Restore <strong>{{ $booking->first_name }} {{ $booking->last_name }}</strong> to <strong>{{ $booking->appointment->starts_at_utc->setTimezone($booking->organization->timezone)->format('M j, Y g:i A T') }}</strong> if the slot is available. The customer will receive an email.</p>
                    <p class="small text-body-secondary mb-0">Payments and refunds stay on record. Any outstanding approvals or payments are still required.
                        @if($booking->appointment->ticketing_enabled) Seat assignments may change. @endif
                    </p>
                @endif
            </div>
            @if($pendingRefunds->isEmpty())
                <form class="flex-shrink-0" method="post" action="{{ route('bookings.restore', $booking) }}" onsubmit="return confirm('Restore this booking and notify the customer?');">
                    @csrf
                    <button class="btn btn-primary w-100" type="submit">Restore booking</button>
                </form>
            @endif
        </div>
    </section>
@endif
@include('bookings.payment-review-link')

<div class="grid">
    <div class="card"><h3>Client</h3><p>{{ $booking->first_name }} {{ $booking->last_name }}</p><p>{{ $booking->email }} @if($booking->phone)<br>{{ $booking->phone }}@endif</p>@if($canManage)<p class="mb-0"><a href="{{ route('customers.show', $booking->contact) }}">View customer history</a></p>@endif</div>
    <div class="card"><h3>{{ $booking->appointment->ticketing_enabled ? 'Event schedule' : 'Schedule' }}</h3>@if($booking->appointment->ticketing_enabled)<p><strong>Doors open:</strong> {{ $booking->appointment->starts_at_utc->setTimezone($booking->booking_timezone)->format('D, M j Y · g:i A') }}<br><strong>Show starts:</strong> {{ $booking->appointment->show_starts_at_utc->setTimezone($booking->booking_timezone)->format('D, M j Y · g:i A') }}@if($booking->appointment->show_ends_at_utc)<br><strong>Show ends:</strong> {{ $booking->appointment->show_ends_at_utc->setTimezone($booking->booking_timezone)->format('g:i A') }}@endif<br><span class="muted">Resource booking ends {{ $booking->appointment->ends_at_utc->setTimezone($booking->booking_timezone)->format('g:i A') }}</span></p>@else<p>{{ $booking->appointment->starts_at_utc->setTimezone($booking->booking_timezone)->format('D, M j Y · g:i A') }} – {{ $booking->appointment->ends_at_utc->setTimezone($booking->booking_timezone)->format('g:i A') }}</p>@endif<p class="muted">Client: {{ $booking->booking_timezone }}</p></div>
    <div class="card"><h3>Price</h3><p>{{ app(\App\Domain\Money\MoneyService::class)->format($booking->price_minor, $booking->currency) }}</p><p>{{ $booking->attendee_count }} attendee(s)</p></div>
</div>

@if($canManage)
<div class="card">
    <div class="d-flex flex-column flex-md-row justify-content-between gap-3 align-items-md-center">
        <div><h2 class="h4 mb-1">Attendance outcome</h2><p class="text-body-secondary mb-0">Record whether this customer attended successfully or was a no-show.</p></div>
        @if(in_array($booking->status->value, ['cancelled','declined'], true))
            <span class="badge text-bg-secondary">Not applicable</span>
        @else
            <div class="d-flex gap-2 align-items-center flex-wrap">
                @if($booking->outcome?->outcome === 'successful')<span class="badge text-bg-success">Successful</span>@elseif($booking->outcome?->outcome === 'no_show')<span class="badge text-bg-danger">No-show</span>@else<span class="badge text-bg-secondary">Not reviewed</span>@endif
                <form method="post" action="{{ route('customers.bookings.outcome', [$booking->contact, $booking]) }}">@csrf<input type="hidden" name="outcome" value="successful"><button class="btn btn-sm btn-outline-success" type="submit">Successful</button></form>
                <form method="post" action="{{ route('customers.bookings.outcome', [$booking->contact, $booking]) }}">@csrf<input type="hidden" name="outcome" value="no_show"><button class="btn btn-sm btn-outline-danger" type="submit">No-show</button></form>
            </div>
        @endif
    </div>
    @php $customerListEntry = $booking->contact->accessEntries->where('status', 'active')->sortByDesc('created_at')->first(); @endphp
    @if($customerListEntry)
        <div class="alert {{ $customerListEntry->list_type === 'blacklist' ? 'alert-danger' : 'alert-success' }} mt-3 mb-0">
            <strong>{{ ucfirst($customerListEntry->list_type) }}:</strong> {{ $customerListEntry->source === 'policy' ? 'automatically included by policy' : 'added manually' }}@if($customerListEntry->reason) — {{ $customerListEntry->reason }}@endif
        </div>
    @endif
</div>
@endif

@if($booking->appointment->ticketing_enabled && $booking->appointment->event_location)
<div class="card"><h2>Event location</h2><p>{!! nl2br(e($booking->appointment->event_location)) !!}</p><p class="muted">Attendee disclosure: {{ $booking->appointment->location_disclosure_mode->label() }}@if($booking->appointment->location_disclosure_mode === \App\Enums\LocationDisclosureMode::HoursBeforeEvent) · {{ $booking->appointment->location_disclosure_hours }} hours before show start @endif</p></div>
@endif

@php
    $money = app(\App\Domain\Money\MoneyService::class);
    $quantityEquipment = $booking->appointment->resources->filter(fn ($resource) => $resource->usesQuantityInventory());
@endphp
@if($quantityEquipment->isNotEmpty())
<div class="card">
    <h2>Equipment allocation</h2>
    <ul>
        @foreach($quantityEquipment as $resource)
            <li>{{ $resource->name }}: {{ (int) ($resource->pivot->quantity_reserved ?? 1) }} of {{ $resource->inventory_quantity }} pieces reserved</li>
        @endforeach
    </ul>
</div>
@endif

@if($canManage)
<div class="card">
    <h2>Deposit settings</h2>
    <p>Staff allocated to a new booking automatically waive resource deposits. A manual override replaces the entire deposit for this booking.</p>
    @if($booking->deposit_override_minor !== null)
        <p>Current override: <strong>{{ $money->format($booking->deposit_override_minor, $booking->currency) }}</strong></p>
    @endif
    @if(! $booking->payments->count() && ! $booking->paid_minor && ! $booking->refunded_minor && ! in_array($booking->status, [\App\Enums\BookingStatus::Cancelled, \App\Enums\BookingStatus::Declined], true))
    <form method="post" action="{{ route('bookings.deposit-override', $booking) }}" data-deposit-override-form>
        @csrf
        <input type="hidden" name="override_global_deposit" value="0">
        <label><input type="checkbox" name="override_global_deposit" value="1" data-deposit-override-toggle @checked(old('override_global_deposit', $booking->deposit_override_minor !== null))> Override global deposit</label>
        <div class="field" data-deposit-override-fields>
            <label for="deposit_override">Total deposit ({{ $booking->currency }})</label>
            <input id="deposit_override" name="deposit_override" inputmode="decimal"  value="{{ old('deposit_override', $money->decimal($booking->deposit_override_minor ?? $booking->deposit_minor, $booking->currency)) }}">
            <p class="muted">Enter zero to waive the deposit. Uncheck to restore the original booking deposit.</p>
        </div>
        @error('deposit_override')<p class="text-danger">{{ $message }}</p>@enderror
        <button class="btn btn-primary" type="submit">Save deposit settings</button>
    </form>
    @else
        <p class="muted">Deposit settings are locked after payment starts or the booking closes. Use the deposit refund action to return a collected deposit.</p>
    @endif
</div>
@endif

@if($booking->deposit_minor > 0)
<div class="card">
    <div class="d-flex justify-content-between gap-3 align-items-start"><div><h2>Refundable resource deposit</h2><p class="mb-0">Collected with the initial payment and returned through the same payment method.</p></div><span class="badge">{{ $money->format($booking->depositRemainingMinor(), $booking->currency) }} remaining</span></div>
    @if($booking->resourceDeposits->isNotEmpty())
    <div class="table-responsive mt-3"><table class="table table-sm align-middle"><thead><tr><th>Resource</th><th>Quantity</th><th>Deposit each</th><th>Total</th><th>Configuration</th></tr></thead><tbody>
    @foreach($booking->resourceDeposits as $deposit)<tr><td>{{ $deposit->resource_name }}@if($deposit->question_label)<div class="small text-body-secondary">Triggered by: {{ $deposit->question_label }}</div>@endif</td><td>{{ $deposit->quantity }}</td><td>{{ $money->format($deposit->unit_amount_minor, $deposit->currency) }}</td><td>{{ $money->format($deposit->amount_minor, $deposit->currency) }}</td><td>{{ match ($deposit->configuration_source) { 'booking_override' => 'Booking override', 'type_override' => 'Appointment type override', 'question_override' => 'Question override', default => 'Resource default' } }}</td></tr>@endforeach
    </tbody></table></div>
    @endif
    <p class="mt-3 mb-1">Original deposit: {{ $money->format($booking->deposit_minor, $booking->currency) }} · Successfully refunded: {{ $money->format($booking->deposit_refunded_minor, $booking->currency) }}</p>
    @if($canManage && $refundableDepositMinor > 0)
    <form class="mt-3" method="post" action="{{ route('bookings.deposit-refunds.store', $booking) }}" data-deposit-refund-form onsubmit="return confirm('Refund this deposit through the original payment method?');">@csrf
        <div class="field"><label for="deposit_refund_mode">Refund amount</label><select id="deposit_refund_mode" name="refund_mode" data-deposit-refund-mode><option value="full">Refund all remaining ({{ $money->format($refundableDepositMinor, $booking->currency) }})</option><option value="partial" @selected(old('refund_mode') === 'partial')>Partial refund</option></select></div>
        <div data-partial-deposit-fields>
            <div class="row"><div class="field"><label for="deposit_refund_amount">Partial amount ({{ $booking->currency }})</label><input id="deposit_refund_amount" inputmode="decimal" name="amount" value="{{ old('amount') }}"></div><div class="field"><label for="deposit_refund_reason">Reason for partial refund</label><input id="deposit_refund_reason" name="reason" maxlength="5000" value="{{ old('reason') }}"><div class="muted">Required so the retained portion has an audit record.</div></div></div>
        </div>
        <button class="btn btn-outline-primary" type="submit">Refund deposit</button>
    </form>
    @elseif($canManage && $booking->depositRemainingMinor() > 0)
    <p class="alert alert-info mt-3 mb-0">No additional collected deposit is available right now. A deposit refund may already be pending, or the deposit has not been paid online.</p>
    @endif
</div>
@endif

<div class="card">
    <div class="d-flex justify-content-between gap-3 align-items-start"><div><h2>Payment ledger</h2><p>Total {{ $money->format($booking->price_minor, $booking->currency) }} · Applied to appointment {{ $money->format($booking->netPaidMinor(), $booking->currency) }} · Tips {{ $money->format($booking->netTipMinor(), $booking->currency) }} · Total received {{ $money->format($booking->netReceivedMinor(), $booking->currency) }} · Outstanding {{ $money->format($booking->outstandingMinor(), $booking->currency) }}</p></div><span class="badge">{{ $booking->payment_status->label() }}</span></div>
    @if($booking->payment_exempt)<div class="alert alert-info">Online prepayment was waived by an allowlist rule. Price history was retained.</div>@endif
    @if($canManage && $booking->payments->isNotEmpty())
        <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Created</th><th>Provider</th><th>Purpose</th><th>Amount</th><th>Status</th><th>Provider reference</th></tr></thead><tbody>
        @foreach($booking->payments as $payment)<tr><td>{{ $payment->created_at->setTimezone($booking->organization->timezone)->format('Y-m-d H:i') }}</td><td>{{ $payment->provider->label() }}</td><td>{{ $payment->purpose->label() }}</td><td>{{ $money->format($payment->amount_minor, $payment->currency) }}@if($payment->tip_amount_minor > 0)<div class="small"><strong>Includes tip: {{ $money->format($payment->tip_amount_minor, $payment->currency) }}</strong></div>@endif</td><td>{{ ucfirst(str_replace('_', ' ', $payment->status->value)) }}@if($payment->failure_message)<div class="small text-danger">{{ $payment->failure_message }}</div>@endif</td><td class="font-monospace small">{{ $payment->provider_capture_id ?: $payment->provider_external_id ?: '—' }}</td></tr>@endforeach
        </tbody></table></div>
    @elseif($canManage)<p class="muted">No online payment attempt has been recorded.</p>@endif
    @if($canManage && $booking->refunds->isNotEmpty())
        <h3 class="h5" id="booking-refunds">Refunds</h3><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Created</th><th>Type</th><th>Amount</th><th>Status</th><th>Requested by</th><th>Reason</th></tr></thead><tbody>
        @foreach($booking->refunds as $refund)<tr><td>{{ $refund->created_at->setTimezone($booking->organization->timezone)->format('Y-m-d H:i') }}</td><td>{{ $refund->refund_type->label() }}</td><td>{{ $money->format($refund->amount_minor, $refund->currency) }}@if($refund->tip_amount_minor > 0)<div class="small"><strong>Includes tip refund: {{ $money->format($refund->tip_amount_minor, $refund->currency) }}</strong></div>@endif</td><td>{{ ucfirst($refund->status->value) }}@if($refund->failure_message)<div class="small text-danger">{{ $refund->failure_message }}</div>@endif @if($refund->status->value !== 'succeeded')<form class="mt-1" method="post" action="{{ route('bookings.refunds.retry', [$booking, $refund]) }}">@csrf<button class="btn btn-sm" type="submit">Retry</button></form>@endif</td><td>{{ $refund->requestedBy?->full_name ?? 'Automatic' }}</td><td>{{ $refund->reason }}</td></tr>@endforeach
        </tbody></table></div>
    @endif
    @if($canManage && $refundablePriceMinor > 0)
        <hr><h3 class="h5">Issue manual refund</h3>
        @if($booking->netTipMinor() > 0)<p>Refunds return tips first, then appointment payments. Refundable deposits use the separate deposit control.</p>@endif
        <form method="post" action="{{ route('bookings.refunds.store', $booking) }}" onsubmit="return confirm('Submit this refund through the original payment provider?');">@csrf
            <div class="row"><div class="field"><label for="refund_amount">Amount ({{ $booking->currency }})</label><input id="refund_amount" inputmode="decimal" name="amount" value="{{ old('amount', $money->decimal($refundablePriceMinor, $booking->currency)) }}" required></div><div class="field"><label for="refund_reason">Reason (visible to client)</label><input id="refund_reason" name="reason" maxlength="5000" required></div></div>
            <button class="btn btn-outline-danger" type="submit">Issue refund</button>
        </form>
    @elseif(! $canManage)
        <p class="muted">Detailed provider and refund records are available to organization managers.</p>
    @endif
</div>

@push('scripts')
<script>
document.querySelectorAll('[data-deposit-override-form]').forEach((form) => {
    const toggle = form.querySelector('[data-deposit-override-toggle]');
    const fields = form.querySelector('[data-deposit-override-fields]');
    const amount = fields.querySelector('input');
    const sync = () => {
        fields.hidden = !toggle.checked;
        amount.disabled = !toggle.checked;
        amount.required = toggle.checked;
    };
    toggle.addEventListener('change', sync);
    sync();
});
document.querySelectorAll('[data-deposit-refund-form]').forEach((form) => {
    const mode = form.querySelector('[data-deposit-refund-mode]');
    const partial = form.querySelector('[data-partial-deposit-fields]');
    const controls = partial.querySelectorAll('input');
    const refresh = () => {
        const enabled = mode.value === 'partial';
        partial.hidden = !enabled;
        controls.forEach((control) => {
            control.disabled = !enabled;
            control.required = enabled;
        });
    };
    mode.addEventListener('change', refresh);
    refresh();
});
</script>
@endpush

@if($booking->tickets->isNotEmpty())
<div class="card table-scroll">
    <h2>Tickets</h2>
    <table class="table table-hover align-middle">
        <thead><tr><th>Code</th><th>Attendee</th><th>Admission</th><th>Status</th><th>Check-in</th><th></th></tr></thead>
        <tbody>@foreach($booking->tickets as $ticket)
            <tr>
                <td class="font-monospace">{{ $ticket->code }}</td>
                <td>{{ trim(($ticket->attendee?->first_name ?? '').' '.($ticket->attendee?->last_name ?? '')) ?: 'Unnamed attendee' }}</td>
                <td>{{ $ticket->seat_display }}</td>
                <td><span class="badge">{{ $ticket->status->label() }}</span></td>
                <td>@if($ticket->checked_in_at_utc){{ $ticket->checked_in_at_utc->setTimezone($booking->organization->timezone)->format('Y-m-d g:i A') }}<div class="muted">{{ $ticket->checkedInBy?->full_name ?? 'Unknown staff' }}</div>@else—@endif</td>
                <td><a class="btn btn-sm" target="_blank" rel="noopener" href="{{ route('tickets.show', [$booking, $ticket]) }}">View / print</a></td>
            </tr>
        @endforeach</tbody>
    </table>
</div>
@endif

@if($booking->appointment->meeting_provider)
<div class="card">
    <h2>Online meeting · {{ $booking->appointment->meeting_provider->label() }}</h2>
    @if($booking->appointment->meeting_status === 'ready' && $booking->appointment->meeting_join_url)
        <div class="actions">
            <a class="btn btn-primary" target="_blank" rel="noopener noreferrer" href="{{ $booking->appointment->meeting_join_url }}">Join meeting</a>
            @if($booking->appointment->meeting_host_url)
                <a class="btn" target="_blank" rel="noopener noreferrer" href="{{ $booking->appointment->meeting_host_url }}">Start as host</a>
            @endif
        </div>
    @elseif($booking->appointment->meeting_status === 'error')
        <div class="alert alert-warning"><strong>Meeting creation failed.</strong> {{ $booking->appointment->meeting_error }}</div>
        @if($canManage)
            <form method="post" action="{{ route('bookings.conference.retry', $booking) }}">@csrf<button class="btn" type="submit">Retry meeting creation</button></form>
        @endif
    @else
        <p class="muted">The meeting link is being prepared.</p>
    @endif
</div>
@endif

@php
    $pendingProposal = $booking->scheduleProposals->first(fn ($proposal) => $proposal->status->value === 'pending' && $proposal->expires_at_utc->isFuture());
    $warningProposals = $booking->scheduleProposals->filter(fn ($proposal) => $proposal->warning_active);
@endphp

@foreach($warningProposals as $warningProposal)
<div class="alert alert-warning" role="alert">
    <strong>Staff availability warning is active.</strong>
    The original appointment is still scheduled, but staff previously reported an availability issue.
    @if($warningProposal->reason)<div class="mt-1"><strong>Reason:</strong> {{ $warningProposal->reason }}</div>@endif
    <div class="mt-1"><strong>Proposal outcome:</strong> {{ $warningProposal->status->label() }}</div>
</div>
@endforeach

<div class="card">
    <div class="d-flex flex-column flex-lg-row justify-content-between gap-3 align-items-lg-start">
        <div>
            <h2>Staff schedule-change proposals</h2>
            <p class="muted">A proposal reserves the alternative time but does not change the current booking until the client accepts it.</p>
        </div>
        @if($pendingProposal)
            <span class="badge text-bg-warning">Awaiting client response</span>
        @endif
    </div>

    @if($pendingProposal)
        <div class="card compact border-warning">
            <p><strong>Current:</strong> {{ $pendingProposal->original_starts_at_utc->setTimezone($booking->booking_timezone)->format('D, M j Y · g:i A') }} – {{ $pendingProposal->original_ends_at_utc->setTimezone($booking->booking_timezone)->format('g:i A') }}</p>
            <p><strong>Proposed:</strong> {{ $pendingProposal->proposed_starts_at_utc->setTimezone($booking->booking_timezone)->format('D, M j Y · g:i A') }} – {{ $pendingProposal->proposed_ends_at_utc->setTimezone($booking->booking_timezone)->format('g:i A') }}</p>
            <p class="muted">Client timezone: {{ $booking->booking_timezone }} · expires {{ $pendingProposal->expires_at_utc->setTimezone($booking->booking_timezone)->format('D, M j Y · g:i A') }}</p>
            @if($pendingProposal->reason)<p><strong>Internal availability reason:</strong> {{ $pendingProposal->reason }}</p>@endif
            @if($pendingProposal->client_message)<p><strong>Message to client:</strong> {{ $pendingProposal->client_message }}</p>@endif
            @if($pendingProposal->proposedBy)<p class="muted">Proposed by {{ $pendingProposal->proposedBy->full_name }}</p>@endif
            @if($canManage || ($pendingProposal->proposed_by_person_id && hash_equals($pendingProposal->proposed_by_person_id, auth()->user()->person_id)))
                <form method="post" action="{{ route('bookings.schedule-proposals.withdraw', [$booking, $pendingProposal]) }}" onsubmit="return confirm('Withdraw this proposal and release the held alternative time?');">
                    @csrf
                    <button class="btn btn-outline-danger" type="submit">Withdraw proposal</button>
                </form>
            @endif
        </div>
    @elseif($canProposeScheduleChange && !in_array($booking->status->value, ['cancelled','declined'], true))
        <form id="staff-proposal-form" method="post" action="{{ route('bookings.schedule-proposals.store', $booking) }}">
            @csrf
            <div class="row g-3">
                <div class="col-12 col-md-4 field">
                    <label for="staff_proposal_date">Alternative date</label>
                    <input id="staff_proposal_date" type="date" required>
                </div>
                <div class="col-12 col-md-4 field">
                    <label for="staff_proposal_timezone">Timezone</label>
                    <select id="staff_proposal_timezone" name="timezone" required>
                        @foreach($timezones as $tz)<option value="{{ $tz }}" @selected($tz === $booking->booking_timezone)>{{ $tz }}</option>@endforeach
                    </select>
                </div>
                <div class="col-12 col-md-4 field">
                    <label for="staff_proposal_expires">Proposal expires after</label>
                    <div class="input-group">
                        <input id="staff_proposal_expires" class="form-control" type="number" name="expires_hours" min="1" max="{{ max(1, (int) config('booking.schedule_proposal_max_ttl_hours', 168)) }}" value="{{ max(1, (int) config('booking.schedule_proposal_default_ttl_hours', 24)) }}" required>
                        <span class="input-group-text">hours</span>
                    </div>
                </div>
            </div>
            <button id="load-staff-proposal-slots" class="btn" type="button">Load available times</button>
            <div id="staff-proposal-message" class="muted mt-2"></div>
            <div id="staff-proposal-slots" class="slot-list"></div>
            <input id="staff_proposal_start" type="hidden" name="starts_at_utc">
            <div class="row g-3 mt-1">
                <div class="col-12 col-lg-6 field">
                    <label for="staff_proposal_reason">Internal availability reason</label>
                    <textarea id="staff_proposal_reason" name="reason" placeholder="Example: I am no longer available at the original time."></textarea>
                </div>
                <div class="col-12 col-lg-6 field">
                    <label for="staff_proposal_client_message">Message to client</label>
                    <textarea id="staff_proposal_client_message" name="client_message" placeholder="Example: I can see you tomorrow at 3 PM instead."></textarea>
                </div>
            </div>
            <button id="send-staff-proposal" class="btn btn-primary" type="submit" disabled>Send schedule proposal</button>
        </form>
    @else
        <p class="muted">No new schedule proposal can be created for this booking.</p>
    @endif

    @if($booking->scheduleProposals->isNotEmpty())
        <hr>
        <h3 class="h5">Proposal history</h3>
        <div class="table-scroll">
            <table class="table table-sm align-middle">
                <thead><tr><th>Created</th><th>Proposed time</th><th>Status</th><th>Proposed by</th></tr></thead>
                <tbody>
                @foreach($booking->scheduleProposals as $proposal)
                    <tr>
                        <td>{{ $proposal->created_at->setTimezone($booking->booking_timezone)->format('Y-m-d H:i') }}</td>
                        <td>{{ $proposal->proposed_starts_at_utc->setTimezone($booking->booking_timezone)->format('Y-m-d H:i') }}</td>
                        <td>{{ $proposal->status->label() }} @if($proposal->warning_active)<span class="badge text-bg-warning">Warning active</span>@endif</td>
                        <td>{{ $proposal->proposedBy?->full_name ?? 'Unknown staff' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

@if($booking->appointment?->externalEvents?->isNotEmpty())
<div class="card">
    <h2>Calendar synchronization</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th>Resource / calendar</th><th>Provider</th><th>Status</th><th>Last synced</th></tr></thead>
            <tbody>
            @foreach($booking->appointment->externalEvents as $externalEvent)
                <tr>
                    <td>{{ $externalEvent->calendar?->connection?->resource?->name ?? 'Resource' }} · {{ $externalEvent->calendar?->name ?? 'Calendar' }}</td>
                    <td>{{ $externalEvent->calendar?->connection?->provider?->label() ?? 'External calendar' }}</td>
                    <td>
                        <span class="badge {{ $externalEvent->sync_status === 'synced' ? 'text-bg-success' : 'text-bg-warning' }}">
                            {{ ucfirst($externalEvent->sync_status) }}
                        </span>
                        @if($externalEvent->last_error)
                            <div class="small text-danger mt-1">{{ $externalEvent->last_error }}</div>
                        @endif
                    </td>
                    <td>{{ $externalEvent->last_synced_at_utc?->format('Y-m-d H:i') ?? '—' }} UTC</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@include('bookings.partials.questionnaire-answers')

@if($booking->requires_event_approval)
<div class="card">
    <h2>Private event admission</h2>
    <p class="muted">Review the questionnaire answers above before deciding. The first coordinator decision is final.</p>
    <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Coordinator</th><th>Email</th><th>Delivery</th><th>Response</th></tr></thead><tbody>
    @foreach($booking->eventAdmissionApprovals as $approvalRow)<tr><td>{{ $approvalRow->coordinator?->full_name ?? 'Coordinator' }}</td><td>{{ $approvalRow->recipient_email }}</td><td>{{ $approvalRow->notification_sent_at_utc ? 'Sent' : 'Not sent' }}</td><td>{{ $approvalRow->status->label() }}</td></tr>@endforeach
    </tbody></table></div>
    @php
        $decision = $booking->eventAdmissionApprovals->first(fn ($item) => in_array($item->status->value, ['accepted', 'declined'], true));
        $pendingApproval = $booking->eventAdmissionApprovals->first(fn ($item) => $item->status->value === 'pending');
    @endphp
    @if($decision)
        <p><span class="badge">{{ $decision->status->label() }}</span> @if($decision->respondedBy)by {{ $decision->respondedBy->full_name }}@endif @if($decision->responded_at_utc)on {{ $decision->responded_at_utc->setTimezone($booking->organization->timezone)->format('D, M j Y · g:i A') }}@endif</p>
        @if($decision->response_note)<p><strong>Internal note:</strong> {{ $decision->response_note }}</p>@endif
    @elseif($pendingApproval && $canManage)
        <form method="post" action="{{ route('bookings.event-admission.respond', [$booking, $pendingApproval]) }}">@csrf
            <div class="field"><label for="event_approval_note">Internal decision note (optional)</label><textarea id="event_approval_note" name="response_note" maxlength="5000"></textarea></div>
            <div class="actions"><button class="btn btn-primary" name="action" value="accepted">Accept and issue tickets</button><button class="btn btn-danger" name="action" value="declined">Decline request</button></div>
        </form>
    @else
        <p class="muted">Awaiting a coordinator decision.</p>
    @endif
</div>
@endif

@if($canManage)
<div class="card"><h2>On-demand staffing</h2><p>Invite group members to fill this appointment’s staffing needs, including people who are not assigned to its appointment type.</p><a class="btn" href="{{ route('bookings.staffing.show', $booking) }}">Manage on-demand staffing</a></div>
@endif

@if($booking->requires_resource_confirmation)
<div class="card">
    <h2>Staff confirmation</h2>
    @forelse($booking->resourceConfirmations as $confirmation)
        @php
            $canRespond = $canManage || ($confirmation->person_id && hash_equals($confirmation->person_id, auth()->user()->person_id));
        @endphp
        <div class="card compact" style="margin-bottom:8px">
            <p><strong>{{ $confirmation->resource->name }}</strong> · <span class="badge">{{ $confirmation->replacement_group ? 'Replacement: '.$confirmation->replacement_group : ($confirmation->is_required ? 'Required' : 'Optional') }}</span> · {{ $confirmation->status->label() }}</p>
            @if($confirmation->responded_at_utc)<p class="muted">Responded {{ $confirmation->responded_at_utc->format('Y-m-d H:i') }} UTC @if($confirmation->respondedBy) by {{ $confirmation->respondedBy->full_name }} @endif</p>@endif
            @if($confirmation->response_note)<p><strong>Note:</strong> {{ $confirmation->response_note }}</p>@endif
            @if($confirmation->status->value === 'pending' && $canRespond)
                <form method="post" action="{{ route('bookings.confirmations.respond', [$booking, $confirmation]) }}">
                    @csrf
                    <div class="field"><label for="confirmation_note_{{ $confirmation->uuid }}">Note (optional)</label><textarea id="confirmation_note_{{ $confirmation->uuid }}" name="response_note"></textarea></div>
                    <div class="actions">
                        <button class="btn btn-primary" type="submit" name="action" value="accepted">Accept</button>
                        <button class="btn btn-danger" type="submit" name="action" value="declined">Decline</button>
                    </div>
                </form>
            @endif
            @if($confirmation->status->value === 'pending' && $canManage)
                <form method="post" class="inline" action="{{ route('bookings.confirmations.remind', [$booking, $confirmation]) }}">@csrf<button class="btn" type="submit">Send reminder</button></form>
            @endif
        </div>
    @empty
        <p class="muted">Confirmation records are created after email/contract prerequisites are complete.</p>
    @endforelse
</div>
@endif

@if($canManage && !in_array($booking->status->value, ['cancelled','declined'], true))
<div class="card">
    <h2>Administrative cancellation</h2>
    <p class="muted">Staff cancellation overrides the client cancellation deadline and automatically applies the snapshotted staff refund percentage.</p>
    <form method="post" action="{{ route('bookings.cancel', $booking) }}" onsubmit="return confirm('Cancel this booking?');">
        @csrf
        <div class="field"><label for="admin_cancel_reason">Reason (optional)</label><textarea id="admin_cancel_reason" name="reason"></textarea></div>
        <button class="btn btn-danger" type="submit">Cancel booking</button>
    </form>
</div>
@endif

@if($booking->attendees->count() > 1)
<div class="card"><h2>Attendees</h2><ol>@foreach($booking->attendees as $attendee)<li>{{ trim(($attendee->first_name ?? '').' '.($attendee->last_name ?? '')) ?: 'Unnamed attendee' }} @if($attendee->email) · {{ $attendee->email }} @endif</li>@endforeach</ol></div>
@endif

@if($booking->contractTemplate)
<div class="card">
    <h2>Signed contract review</h2>
    @forelse($booking->contractSubmissions as $submission)
        <div class="card compact">
            <p><strong>{{ ucfirst($submission->status->value) }}</strong> · submitted {{ $submission->submitted_at_utc->format('Y-m-d H:i') }} UTC</p>
            <ul>@foreach($submission->files as $file)<li><a href="{{ route('bookings.signed-file', [$booking, $file]) }}">{{ $file->original_name }}</a> <span class="muted">({{ number_format($file->size_bytes / 1024, 1) }} KiB)</span></li>@endforeach</ul>
            @if($submission->review_notes)<p><strong>Notes:</strong> {{ $submission->review_notes }}</p>@endif
            @if($submission->status->value === 'pending' && $canManage)
                <form method="post" action="{{ route('bookings.contract.review', [$booking, $submission]) }}">
                    @csrf
                    <div class="field"><label for="review_notes_{{ $submission->uuid }}">Review notes</label><textarea id="review_notes_{{ $submission->uuid }}" name="review_notes"></textarea></div>
                    <div class="actions">
                        <button class="btn btn-primary" name="status" value="approved" type="submit">Approve contract</button>
                        <button class="btn btn-danger" name="status" value="rejected" type="submit">Reject / request resubmission</button>
                    </div>
                </form>
            @endif
        </div>
    @empty
        <p class="muted">No signed contract has been submitted.</p>
    @endforelse
</div>
@endif

@if(!$pendingProposal && $canProposeScheduleChange && !in_array($booking->status->value, ['cancelled','declined'], true))
@push('scripts')
<script>
(() => {
    const load = document.getElementById('load-staff-proposal-slots');
    const date = document.getElementById('staff_proposal_date');
    const timezone = document.getElementById('staff_proposal_timezone');
    const slots = document.getElementById('staff-proposal-slots');
    const message = document.getElementById('staff-proposal-message');
    const start = document.getElementById('staff_proposal_start');
    const send = document.getElementById('send-staff-proposal');
    if (!load) return;
    load.addEventListener('click', async () => {
        slots.innerHTML = ''; start.value = ''; send.disabled = true;
        if (!date.value) { message.textContent = 'Choose an alternative date first.'; return; }
        message.textContent = 'Loading available times…';
        const url = new URL(@json(route('bookings.schedule-proposals.slots', $booking)), window.location.origin);
        url.searchParams.set('date', date.value);
        url.searchParams.set('timezone', timezone.value);
        const response = await fetch(url, {headers:{'Accept':'application/json'}});
        const data = await response.json();
        if (!response.ok) { message.textContent = data.message || 'Unable to load available times.'; return; }
        if (!data.slots.length) { message.textContent = 'No alternative time slots are available for that date.'; return; }
        message.textContent = 'Choose the time you want to propose:';
        data.slots.forEach((slot) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'slot-button';
            button.innerHTML = '<strong>'+slot.client_label+'</strong><small>Organization: '+slot.organization_label+'</small>';
            button.addEventListener('click', () => {
                document.querySelectorAll('#staff-proposal-slots .slot-button').forEach((el) => el.classList.remove('border-primary','shadow-sm'));
                button.classList.add('border-primary','shadow-sm');
                start.value = slot.starts_at_utc;
                send.disabled = false;
            });
            slots.appendChild(button);
        });
    });
    document.getElementById('staff-proposal-form').addEventListener('submit', (event) => {
        if (!start.value) {
            event.preventDefault();
            message.textContent = 'Choose an available alternative time first.';
        }
    });
})();
</script>
@endpush
@endif

@endsection
