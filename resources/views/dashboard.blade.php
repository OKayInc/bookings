@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
<div class="card">
<h1>{{ $organization->name }}</h1>
<p class="muted">Active organization · {{ $organization->timezone }} · {{ $organization->currency }}</p>
<div class="actions"><a class="btn" href="{{ route('organizations.index') }}">Switch organization</a><a class="btn" href="{{ route('admin.health') }}">System health</a></div>
</div>
@if($overduePayments?->total())
    @include('dashboard.overdue-payments')
@endif
@if($staffingWarnings->isNotEmpty())
<section class="card"><h2>Staffing needs attention</h2><p>These upcoming appointments have unfilled staffing positions and no outstanding invitations.</p>
<div class="table-responsive"><table class="table"><thead><tr><th>Group</th><th>Appointment</th><th>Accepted / desired</th><th>Action</th></tr></thead><tbody>
@foreach($staffingWarnings as $staffing)
<tr><td>{{ $staffing->group_name }}</td><td>{{ $staffing->starts_at_utc->setTimezone($organization->timezone)->format('M j, g:i A') }}</td><td>{{ $staffing->accepted_count }} / {{ $staffing->desired_staff }} (minimum {{ $staffing->minimum_staff }})</td><td><a class="btn" href="{{ route('bookings.staffing.show', $staffing->appointment->bookings->first()) }}">Find staff</a></td></tr>
@endforeach
</tbody></table></div></section>
@endif
@if($startupChecklist)
    @include('dashboard.startup-checklist')
@endif
@include('dashboard.upcoming-bookings')
<div class="grid">
<div class="card"><div class="stat">{{ $memberCount }}</div><div class="muted">Members</div></div>
<div class="card"><div class="stat">{{ $resourceCount }}</div><div class="muted">Resources</div></div>
<div class="card"><div class="stat">{{ $appointmentTypeCount }}</div><div class="muted">Appointment types</div></div>
</div>
@endsection
