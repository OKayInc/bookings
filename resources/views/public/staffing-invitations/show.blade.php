@extends('layouts.public')
@section('title', 'Availability invitation')
@section('content')
@php($staffing = $invitation->request)
@php($timezone = $staffing->appointment->scheduling_timezone)
<div class="page-heading"><h1>Can you help?</h1><p>{{ $staffing->organization->name }} · {{ $staffing->appointment->appointmentType->name }}</p></div>
<div class="card">
    <p><strong>Role:</strong> {{ $staffing->group_name }}</p>
    <p><strong>Invited resource:</strong> {{ $invitation->resource->name }}</p>
    <p><strong>Starts:</strong> {{ $staffing->starts_at_utc->setTimezone($timezone)->format('D, M j Y · g:i A') }}</p>
    <p><strong>Ends:</strong> {{ $staffing->ends_at_utc->setTimezone($timezone)->format('D, M j Y · g:i A') }} ({{ $timezone }})</p>
    @if($location !== '')<p><strong>Location:</strong> {{ $location }}</p>@endif
    <p><strong>Reply by:</strong> {{ $invitation->expires_at_utc->setTimezone($timezone)->format('D, M j Y · g:i A') }} ({{ $timezone }})</p>
    <p>Your acceptance is confirmed only if you are still available and a position remains open.</p>
    <form method="post" action="{{ route('public.staffing-invitations.respond', [$invitation, $token]) }}">@csrf
        <div class="field"><label for="response_note">Note (optional)</label><textarea id="response_note" name="response_note" maxlength="2000">{{ old('response_note') }}</textarea></div>
        <div class="actions"><button class="btn btn-primary" name="action" value="accepted">Accept invitation</button><button class="btn btn-danger" name="action" value="declined">I cannot attend</button></div>
    </form>
</div>
@endsection
