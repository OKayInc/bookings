@extends('layouts.app')
@section('title', 'On-demand staffing')
@section('content')
<div class="actions" style="justify-content:space-between"><h1>On-demand staffing: {{ $appointmentType->name }}</h1><div class="actions"><a class="btn" href="{{ route('resource-groups.index') }}">Resource groups</a><a class="btn" href="{{ route('appointment-types.edit', $appointmentType) }}">Appointment type</a></div></div>
<p>Choose the groups that can provide replacements for this appointment type. The minimum controls whether staff confirmation is complete; the desired number tells the business how many people it would like to have.</p>
<p class="muted">Use minimum 0 and desired 1 for an optional helper. Use minimum 2 and desired 2 when two people must accept. These settings apply only to new appointments. Existing appointments and their confirmations are kept unchanged.</p>
<div class="section-card">
    <h2>Configured groups</h2>
    <div class="table-responsive"><table class="table"><thead><tr><th>Group</th><th>Minimum</th><th>Desired</th><th>Initial candidates</th><th>Actions</th></tr></thead><tbody>
    @forelse($rules as $rule)
        <tr><td>{{ $rule->group->name }}{{ $rule->group->is_active ? '' : ' (inactive)' }}</td><td>{{ $rule->minimum_staff }}</td><td>{{ $rule->desired_staff }}</td><td>{{ $rule->initialResources->pluck('name')->join(', ') ?: 'None; invite on demand' }}</td><td><div class="actions"><a class="btn" href="{{ route('appointment-types.staffing.edit', [$appointmentType, 'group' => $rule->group->uuid]) }}">Edit</a><form method="post" action="{{ route('appointment-types.staffing.destroy', [$appointmentType, $rule]) }}">@csrf @method('DELETE')<button class="btn btn-outline-danger" type="submit">Remove from type</button></form></div></td></tr>
    @empty
        <tr><td colspan="5">No on-demand groups are configured. The existing resource behavior is unchanged.</td></tr>
    @endforelse
    </tbody></table></div>
</div>
<div class="section-card">
    <h2>Configure a group</h2>
    @if($groups->isEmpty())
        <p><a href="{{ route('resource-groups.create') }}">Create an organization resource group</a> first.</p>
    @else
        <form method="get" action="{{ route('appointment-types.staffing.edit', $appointmentType) }}" class="row g-2 align-items-end mb-3"><div class="col-12 col-md-8"><label class="form-label" for="select-group">Organization group</label><select class="form-select" name="group" id="select-group">@foreach($groups as $group)<option value="{{ $group->uuid }}" @selected($selectedGroup?->is($group))>{{ $group->name }}{{ $group->is_active ? '' : ' (inactive)' }}</option>@endforeach</select></div><div class="col-12 col-md-4"><button class="btn" type="submit">Choose group</button></div></form>
        @if($selectedGroup?->is_active)
            <form method="post" action="{{ route('appointment-types.staffing.store', $appointmentType) }}" class="form-stack">
                @csrf
                <input type="hidden" name="group_uuid" value="{{ $selectedGroup->uuid }}">
                <h3>{{ $selectedGroup->name }}</h3>
                <p>{{ $selectedGroup->escalation_mode === 'automatic' ? 'Automatically invites the next eligible member when a vacancy remains.' : 'The business chooses whom to invite when a vacancy remains.' }} <a href="{{ route('resource-groups.edit', $selectedGroup) }}">Edit group defaults and membership</a></p>
                <div class="row g-3"><div class="col-12 col-md-6"><label class="form-label" for="minimum-staff">Minimum required</label><input class="form-control" id="minimum-staff" type="number" name="minimum_staff" min="0" max="100" required value="{{ old('minimum_staff', $selectedRule?->minimum_staff ?? 0) }}"></div><div class="col-12 col-md-6"><label class="form-label" for="desired-staff">Desired staffing</label><input class="form-control" id="desired-staff" type="number" name="desired_staff" min="1" max="100" required value="{{ old('desired_staff', $selectedRule?->desired_staff ?? 1) }}"></div></div>
                <div>
                    <h3>Initial candidates</h3>
                    <p class="muted">Choose resources explicitly set to Optional on this type, or select a complete existing replacement group. Other organization group members remain available for on-demand invitations without being assigned to the type. Set an inherited requirement to Optional first so changing an organization default cannot change this group’s duties.</p>
                    @php
                        $memberIds = $selectedGroup->members->modelKeys();
                        $selected = old('initial_resources', $selectedRule?->initialResources->pluck('uuid')->all() ?? []);
                        $candidates = $resources->filter(fn ($resource) => $resource->type === 'person' && in_array($resource->getKey(), $memberIds, true));
                    @endphp
                    @forelse($candidates as $resource)
                        <label class="d-block mb-2"><input type="checkbox" name="initial_resources[]" value="{{ $resource->uuid }}" @checked(in_array($resource->uuid, $selected, true))> {{ $resource->name }} <span class="muted">({{ $resource->pivot->requirement_mode }}{{ $resource->pivot->replacement_group ? ': '.$resource->pivot->replacement_group : '' }})</span></label>
                    @empty
                        <p>No group members are currently assigned to this appointment type. You can still configure the group and invite members on demand.</p>
                    @endforelse
                </div>
                <button class="btn btn-primary" type="submit">Save staffing group</button>
            </form>
        @else
            <p>Activate this group before adding or changing its appointment-type settings.</p>
        @endif
    @endif
</div>
@endsection
