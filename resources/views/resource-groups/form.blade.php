@extends('layouts.app')
@section('title', $group ? 'Edit resource group' : 'Add resource group')
@section('content')
<div class="actions" style="justify-content:space-between"><h1>{{ $group ? 'Edit '.$group->name : 'Add resource group' }}</h1><a class="btn" href="{{ route('resource-groups.index') }}">Resource groups</a></div>
<p>Group membership makes people available as candidates. It does not assign them to appointment types or reserve their time.</p>
<form method="post" action="{{ $group ? route('resource-groups.update', $group) : route('resource-groups.store') }}" class="form-stack">
    @csrf
    @if($group) @method('PUT') @endif
    <div class="section-card">
        <label class="form-label" for="group-name">Group name</label>
        <input class="form-control" id="group-name" name="name" maxlength="80" required value="{{ old('name', $group?->name) }}" placeholder="Help, photographers or servers">
        <input type="hidden" name="is_active" value="0"><label class="mt-3"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $group?->is_active ?? true))> Active</label>
        <p class="muted">Inactive groups stop new invitations. Existing accepted assignments are kept.</p>
    </div>
    <div class="section-card">
        <h2>On-demand invitations</h2>
        <div class="row g-3">
            <div class="col-12 col-md-6"><label class="form-label" for="group-mode">When more people are needed</label><select class="form-select" id="group-mode" name="escalation_mode"><option value="manual" @selected(old('escalation_mode', $group?->escalation_mode ?? 'manual') === 'manual')>Let the business choose whom to invite</option><option value="automatic" @selected(old('escalation_mode', $group?->escalation_mode) === 'automatic')>Automatically invite the next eligible person</option></select></div>
            <div class="col-12 col-md-6"><label class="form-label" for="group-timeout">Response time (minutes)</label><input class="form-control" id="group-timeout" type="number" name="response_timeout_minutes" min="1" max="10080" required value="{{ old('response_timeout_minutes', $group?->response_timeout_minutes ?? 120) }}"></div>
            <div class="col-12 col-md-6"><label class="form-label" for="group-cutoff">Stop invitations before the appointment (minutes)</label><input class="form-control" id="group-cutoff" type="number" name="cutoff_minutes" min="0" max="10080" required value="{{ old('cutoff_minutes', $group?->cutoff_minutes ?? 60) }}"></div>
            <div class="col-12 col-md-6"><label class="form-label" for="group-limit">Maximum on-demand invitations per appointment</label><input class="form-control" id="group-limit" type="number" name="max_invitations" min="1" max="100" required value="{{ old('max_invitations', $group?->max_invitations ?? 20) }}"></div>
        </div>
        <p class="muted mt-3">Automatic invitations follow the lowest priority number first. A person who declined is not invited again for the same appointment. You can pause automatic invitations from an appointment.</p>
        <p class="muted">These defaults are saved with each new appointment. Changing them here does not change existing appointments.</p>
    </div>
    <div class="section-card">
        <h2>Group members</h2>
        <p class="muted">Only people resources with an email address are listed. <a href="{{ route('resources.index') }}">Manage resources</a>.</p>
        @php
            $selectedMembers = old('members', $group?->members->pluck('uuid')->all() ?? []);
            $automaticMembers = old('automatic_members', $group?->members->filter(fn ($r) => $r->pivot->automatic_eligible)->pluck('uuid')->all() ?? $resources->pluck('uuid')->all());
            $currentMembers = $group?->members->keyBy('uuid');
        @endphp
        <div class="table-responsive"><table class="table"><thead><tr><th>Member</th><th>Priority</th><th>Automatic invitations</th></tr></thead><tbody>
        @forelse($resources as $resource)
            <tr>
                <td><label><input type="checkbox" name="members[]" value="{{ $resource->uuid }}" @checked(in_array($resource->uuid, $selectedMembers, true))> {{ $resource->name }}</label><div class="muted">{{ $resource->person->primary_email }}{{ $resource->is_active ? '' : ' · Inactive resource' }}</div></td>
                <td><label class="visually-hidden" for="priority-{{ $resource->uuid }}">Priority for {{ $resource->name }}</label><input class="form-control" id="priority-{{ $resource->uuid }}" type="number" name="priorities[{{ $resource->uuid }}]" min="0" max="100000" value="{{ old('priorities.'.$resource->uuid, $currentMembers?->get($resource->uuid)?->pivot->priority ?? 100) }}" style="max-width:8rem"></td>
                <td><label><input type="checkbox" name="automatic_members[]" value="{{ $resource->uuid }}" @checked(in_array($resource->uuid, $automaticMembers, true))> Eligible</label></td>
            </tr>
        @empty
            <tr><td colspan="3">Add a person resource with an email address before adding group members.</td></tr>
        @endforelse
        </tbody></table></div>
    </div>
    <button type="submit" class="btn btn-primary">Save group</button>
</form>
@endsection
