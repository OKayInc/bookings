@extends('layouts.app')
@section('title', 'Appointment Types')
@section('content')
<div class="actions page-heading" style="justify-content:space-between">
    <div><h1>Appointment Types</h1><p class="muted">Configure the appointment types you need. If your business offers different kinds of services, you may need more than one appointment type.</p></div>
    <a class="btn btn-primary" href="{{ route('appointment-types.create') }}">Add appointment type</a>
</div>
<form method="GET" action="{{ route('appointment-types.index') }}" class="card p-3 mb-3" role="search" aria-label="Search appointment types">
    <input type="hidden" name="sort" value="{{ $sort }}">
    <input type="hidden" name="direction" value="{{ $direction }}">
    <div class="row g-3">
        <div class="col-12 col-lg-4">
            <label for="type-search" class="form-label">Search appointment types</label>
            <input id="type-search" type="search" name="q" maxlength="200" class="form-control" value="{{ $filters['q'] }}" placeholder="Name, slug or description">
        </div>
        <div class="col-12 col-sm-6 col-lg-2">
            <label for="type-status" class="form-label">Status</label>
            <select id="type-status" name="status" class="form-select">
                <option value="">All</option>
                @foreach(['active' => 'Active', 'inactive' => 'Inactive'] as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-2">
            <label for="type-visibility" class="form-label">Access</label>
            <select id="type-visibility" name="visibility" class="form-select">
                <option value="">All</option>
                @foreach(collect(\App\Enums\AppointmentVisibility::cases())->mapWithKeys(fn ($case) => [$case->value => ucwords(str_replace('_', ' ', $case->value))]) as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['visibility'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-2">
            <label for="type-attendance" class="form-label">Attendance</label>
            <select id="type-attendance" name="attendance" class="form-select">
                <option value="">All</option>
                @foreach(collect(\App\Enums\AttendanceMode::cases())->mapWithKeys(fn ($case) => [$case->value => ucfirst($case->value)]) as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['attendance'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-2">
            <label for="type-contract" class="form-label">Contract</label>
            <select id="type-contract" name="contract" class="form-select">
                <option value="">All</option>
                @foreach(['attached' => 'Attached', 'none' => 'None'] as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['contract'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <p class="muted mt-2">Click a heading to change the sort order. Duration and Price sort by their displayed descriptions.</p>
    <div class="d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary">Search</button>
        <a class="btn btn-outline-secondary" href="{{ route('appointment-types.index') }}">Clear filters</a>
    </div>
</form>
<p class="muted" role="status">{{ $appointmentTypes->count() }} appointment types found</p>
<div class="card table-scroll"><table class="table table-hover align-middle">
    <thead><tr>
        @foreach(['name' => 'Name', 'access' => 'Access', 'duration' => 'Duration', 'price' => 'Price', 'attendance' => 'Attendance', 'resources' => 'Resources', 'contract' => 'Contract', 'status' => 'Status'] as $column => $label)
            @php
                $active = $sort === $column;
                $nextDirection = $active && $direction === 'asc' ? 'desc' : 'asc';
            @endphp
            <th scope="col" aria-sort="{{ $active ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                <a class="text-nowrap" href="{{ route('appointment-types.index', array_merge($filters, ['sort' => $column, 'direction' => $nextDirection])) }}" aria-label="Sort by {{ $label }}, {{ $nextDirection === 'asc' ? 'ascending' : 'descending' }}">
                    {{ $label }} <span aria-hidden="true">{{ $active ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span>
                </a>
            </th>
        @endforeach
        <th scope="col"><span class="visually-hidden">Actions</span></th>
    </tr></thead>
    <tbody>
    @forelse($appointmentTypes as $type)
        <tr>
            <td>
                <strong>{{ $type->name }}</strong><div class="muted">/{{ $type->slug }}</div>
                @if($type->requires_resource_confirmation)<span class="badge">staff confirmation</span>@endif
                @if($type->ticketing_enabled)<span class="badge text-bg-primary">ticketed event</span>@endif
                @if($type->private_event_enabled)<span class="badge text-bg-warning">private approval</span>@endif
            </td>
            <td>
                {{ ucwords(str_replace('_', ' ', $type->visibility->value)) }}
                @if($type->visibility->value === 'public' || $type->visibility->value === 'password_protected')
                    <div><a target="_blank" rel="noopener" href="{{ route('public.appointment-types.show', ['organizationSlug' => $type->organization->slug, 'appointmentSlug' => $type->slug]) }}">Open page</a></div>
                @elseif($type->visibility->value === 'unlisted')
                    <div><a target="_blank" rel="noopener" href="{{ route('public.appointment-types.unlisted', ['organizationSlug' => $type->organization->slug, 'token' => $type->public_token]) }}">Open secret link</a></div>
                @endif
            </td>
            <td>{{ $summary->duration($type) }}<div class="muted">{{ $summary->season($type) }}</div><div class="muted">{{ $summary->bookingNotice($type) }}</div><div class="muted">Buffer {{ $type->buffer_before_minutes }}m before / {{ $type->buffer_after_minutes }}m after</div></td>
            <td>{{ $summary->pricing($type) }}</td>
            <td>{{ $summary->attendance($type) }}</td>
            <td>{{ $type->resources_count }}</td>
            <td>{{ $type->has_contract ? 'Attached' : 'None' }}</td>
            <td>{{ $type->is_active ? 'Active' : 'Inactive' }}</td>
            <td>
                <div class="actions">
                    <a class="btn" href="{{ route('appointment-types.edit', $type) }}">Edit</a><a class="btn" href="{{ route('appointment-types.questionnaire.index', $type) }}">Questionnaire</a><a class="btn" href="{{ route('appointment-types.calendars.edit', $type) }}">Calendars</a>
                    @can('manage', $type)
                        <form method="post" action="{{ route('appointment-types.duplicate', $type) }}">
                            @csrf
                            <button class="btn" type="submit">Duplicate</button>
                        </form>
                    @endcan
                    @if($type->bookings_count === 0)
                        <form method="post" action="{{ route('appointment-types.destroy', $type) }}" onsubmit="return confirm('Permanently delete this appointment type? This cannot be undone.')">
                            @csrf @method('DELETE')
                            <button class="btn btn-danger" type="submit">Delete</button>
                        </form>
                    @elseif($type->is_active)
                        <form method="post" action="{{ route('appointment-types.disable', $type) }}" onsubmit="return confirm('Disable this appointment type? Existing bookings will be kept.')">
                            @csrf @method('PATCH')
                            <button class="btn btn-danger" type="submit">Disable</button>
                        </form>
                    @else
                        <span class="muted">Booking history preserved</span>
                    @endif
                </div>
                @if($type->bookings_count > 0)
                    <div class="muted" style="margin-top:4px">{{ $type->bookings_count }} historical booking{{ $type->bookings_count === 1 ? '' : 's' }}</div>
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="9">No appointment types found. Try changing or clearing the filters.</td></tr>
    @endforelse
    </tbody>
</table></div>
@endsection
