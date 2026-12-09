@extends('layouts.app')
@section('title', 'Physical addresses')
@section('content')
<div class="actions" style="justify-content:space-between">
    <h1>Physical addresses — {{ $organization->name }}</h1>
    <a class="btn" href="{{ route('organizations.index') }}">Organizations</a>
</div>
<p class="muted">An organization can have any number of verified locations. These addresses are private to organization management for now.</p>
<div class="card mb-4" style="max-width:800px">
    <h2>Saved addresses</h2>
    @forelse($addresses as $address)
        <div class="border-bottom py-3">
            <strong>{{ $address->label }}</strong>
            <div>{{ $address->formatted_address }}</div>
            <div class="small text-body-secondary">Verified {{ $address->verified_at->format('Y-m-d') }}</div>
            <div class="actions mt-2 flex-wrap">
                <a class="btn" href="{{ route('organizations.addresses.edit', [$organization, $address]) }}">Edit</a>
                <form method="post" action="{{ route('organizations.addresses.destroy', [$organization, $address]) }}" onsubmit="return confirm('Remove this address?')">
                    @csrf @method('DELETE')
                    <button class="btn btn-outline-danger" type="submit">Remove</button>
                </form>
            </div>
        </div>
    @empty
        <p>No addresses saved. You may leave this list empty.</p>
    @endforelse
</div>
<div class="card" style="max-width:800px">
    <h2>Add an address</h2>
    @include('organizations.addresses.form', ['address' => null])
</div>
@endsection
