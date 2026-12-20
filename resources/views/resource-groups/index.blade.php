@extends('layouts.app')
@section('title', 'Resource groups')
@section('content')
<div class="actions" style="justify-content:space-between">
    <h1>Resource groups</h1>
    <div class="actions"><a class="btn" href="{{ route('resources.index') }}">Resources</a><a class="btn btn-primary" href="{{ route('resource-groups.create') }}">Add group</a></div>
</div>
<p>Keep a roster of people who can fill the same role. Membership is independent of the resources assigned to an appointment type.</p>
<p class="muted">For example, the Help group can include Help1, Help2 and Help3 while an appointment type initially uses only Help1 and Help2. If they cannot attend, invite Help3 for that appointment.</p>
<div class="table-responsive"><table class="table">
    <thead><tr><th>Group</th><th>Members</th><th>Invitations</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    @forelse($groups as $group)
        <tr><td>{{ $group->name }}</td><td>{{ $group->members_count }}</td><td>{{ $group->escalation_mode === 'automatic' ? 'Automatic escalation' : 'Manual invitations' }}</td><td>{{ $group->is_active ? 'Active' : 'Inactive' }}</td><td><a class="btn" href="{{ route('resource-groups.edit', $group) }}">Edit</a></td></tr>
    @empty
        <tr><td colspan="5">No resource groups yet.</td></tr>
    @endforelse
    </tbody>
</table></div>
{{ $groups->links('pagination::bootstrap-5') }}
@endsection
