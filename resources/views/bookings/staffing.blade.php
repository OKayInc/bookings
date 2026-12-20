@extends('layouts.app')
@section('title', 'On-demand staffing')
@section('content')
@php
    $appointment = $booking->appointment;
    $timezone = $appointment->scheduling_timezone;
    $active = !in_array($booking->status->value, ['cancelled', 'declined'], true) && $appointment->starts_at_utc->isFuture();
@endphp
<div class="actions" style="justify-content:space-between"><h1>On-demand staffing</h1><a class="btn" href="{{ route('bookings.show', $booking) }}">Back to booking</a></div>
<p>{{ $booking->appointmentType->name }} · {{ $appointment->starts_at_utc->setTimezone($timezone)->format('D, M j Y · g:i A') }} ({{ $timezone }})</p>
<p class="muted">These staffing requests belong to the appointment and are shared by all its bookings. Minimum staffing controls confirmation; desired staffing controls how many positions to fill.</p>
@forelse($appointment->staffingRequests as $staffing)
@php
    $accepted = $staffing->invitations->where('status', 'accepted')->count();
    $pending = $staffing->invitations->where('status', 'pending')->count();
    $availableGroup = $groups->first(fn ($item) => $item->getKey() === $staffing->resource_group_id);
    $askedPeople = $staffing->invitations->pluck('person_id')->all();
    $candidates = $availableGroup?->members->reject(fn ($member) => in_array($member->person_id, $askedPeople, true)) ?? collect();
    $canInvite = $active && $staffing->activated_at_utc && !$staffing->closed_at_utc && $accepted < $staffing->desired_staff;
@endphp
<section class="card card-body mb-3" aria-labelledby="staffing-{{ $staffing->uuid }}">
    <h2 id="staffing-{{ $staffing->uuid }}">{{ $staffing->group_name }}</h2>
    <p><strong>{{ $accepted }} accepted</strong> · {{ $pending }} awaiting a reply · minimum {{ $staffing->minimum_staff }} · desired {{ $staffing->desired_staff }}</p>
    <p><span class="badge">{{ ['waiting' => 'Awaiting booking prerequisites', 'awaiting' => 'Awaiting responses', 'filled' => 'Filled', 'action_required' => 'Action required', 'closed' => 'Closed'][$staffing->status] ?? $staffing->status }}</span> · {{ $staffing->escalation_mode === 'automatic' ? 'Automatic invitations' : 'Manual invitations' }}{{ $staffing->automatic_paused ? ' (paused)' : '' }}</p>
    @if($accepted < $staffing->minimum_staff)<div class="alert alert-warning">The minimum is not filled. This appointment is awaiting staff confirmation; exhausting invitations does not cancel its bookings.</div>
    @elseif($accepted < $staffing->desired_staff)<p class="muted">The desired count is not filled. This shortage does not block confirmation.</p>@endif
    @if($canInvite)
        <form method="post" action="{{ route('bookings.staffing.invite', [$booking, $staffing]) }}" class="row g-2 align-items-end mb-3">
            @csrf
            <div class="col-12 col-md-8"><label class="form-label" for="candidate-{{ $staffing->uuid }}">Invite another group member</label>
                <select class="form-select" id="candidate-{{ $staffing->uuid }}" name="resource_uuid" required @disabled($candidates->isEmpty())>
                    <option value="">Choose a person</option>@foreach($candidates as $candidate)<option value="{{ $candidate->uuid }}">{{ $candidate->name }}</option>@endforeach
                </select>
            </div><div class="col-12 col-md-4"><button class="btn btn-primary w-100" @disabled($candidates->isEmpty())>Send invitation</button></div>
        </form>
        <p class="muted">Group members can be invited even when they are not assigned to this appointment type. Availability is checked when sending and accepting. A pending on-demand invitation does not reserve the person.</p>
        @if($candidates->isEmpty())<p>No unasked members are available in this group. Review its membership in <a href="{{ route('resource-groups.index') }}">Resource groups</a>.</p>@endif
    @endif
    @if($active && !$staffing->closed_at_utc && $staffing->escalation_mode === 'automatic')
        <form method="post" action="{{ route('bookings.staffing.pause', [$booking, $staffing]) }}" class="mb-3">@csrf<input type="hidden" name="paused" value="{{ $staffing->automatic_paused ? '0' : '1' }}"><button class="btn">{{ $staffing->automatic_paused ? 'Resume automatic invitations' : 'Pause automatic invitations' }}</button></form>
        <p class="muted">Response window: {{ $staffing->response_timeout_minutes }} minutes. Automatic offers stop {{ $staffing->cutoff_minutes }} minutes before the start, after {{ $staffing->max_invitations }} on-demand invitations, or when the desired count is filled. Manual invitations remain available before the start.</p>
    @endif
    <div class="table-responsive"><table class="table"><thead><tr><th>Person</th><th>Source</th><th>Response</th><th>Deadline</th><th>Action</th></tr></thead><tbody>
        @forelse($staffing->invitations as $invitation)
            <tr><td>{{ $invitation->resource->name }}</td><td>{{ $invitation->origin === 'configured' ? 'Configured candidate' : 'On demand' }}</td>
                <td>{{ $invitation->status === 'superseded' ? 'Not needed' : ucfirst($invitation->status) }}@if($invitation->response_note)<br><span class="small">{{ $invitation->response_note }}</span>@endif</td>
                <td>{{ $invitation->expires_at_utc?->setTimezone($timezone)->format('M j, g:i A') ?? '—' }}</td>
                <td>@if($active && in_array($invitation->status, ['waiting', 'pending'], true))<form method="post" action="{{ route('bookings.staffing.withdraw', [$booking, $invitation]) }}">@csrf<button class="btn btn-sm btn-outline-danger">Withdraw</button></form>@else—@endif</td>
            </tr>
        @empty<tr><td colspan="5">No invitations sent yet.</td></tr>@endforelse
    </tbody></table></div>
</section>
@empty<p>No on-demand staffing groups have been added to this appointment. Its existing resource confirmations are unchanged.</p>@endforelse
@if($active)
@php($unusedGroups = $groups->reject(fn ($group) => $appointment->staffingRequests->contains('resource_group_id', $group->getKey())))
<section class="card card-body"><h2>Add a group for this appointment</h2>
<p>This adds a separate staffing request to this appointment. Existing resource assignments and confirmation responses keep their meaning. A minimum above zero makes confirmation depend on this new group being filled.</p>
@if($unusedGroups->isNotEmpty())
<form method="post" action="{{ route('bookings.staffing.store', $booking) }}" class="row g-3">@csrf
    <div class="col-12 col-md-6"><label class="form-label" for="group_uuid">Group</label><select class="form-select" id="group_uuid" name="group_uuid" required>@foreach($unusedGroups as $group)<option value="{{ $group->uuid }}">{{ $group->name }} ({{ $group->escalation_mode }})</option>@endforeach</select></div>
    <div class="col-6 col-md-3"><label class="form-label" for="minimum_staff">Minimum</label><input class="form-control" id="minimum_staff" name="minimum_staff" type="number" min="0" max="100" value="{{ old('minimum_staff', 0) }}" required></div>
    <div class="col-6 col-md-3"><label class="form-label" for="desired_staff">Desired</label><input class="form-control" id="desired_staff" name="desired_staff" type="number" min="1" max="100" value="{{ old('desired_staff', 1) }}" required></div>
    <div class="col-12"><button class="btn btn-primary">Add staffing request</button></div>
</form>
@else<p>Create or review groups under <a href="{{ route('resource-groups.index') }}">Resources → Resource groups</a>.</p>@endif
</section>
@endif
@endsection
