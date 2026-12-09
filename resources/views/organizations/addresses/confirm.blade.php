@extends('layouts.app')
@section('title', 'Confirm physical address')
@section('content')
<div class="card" style="max-width:800px">
    <h1>Confirm the verified address</h1>
    <p>Review the address before saving it for {{ $organization->name }}. Google may have corrected spelling, added a postal code or standardized the format.</p>
    <p><strong>Location name:</strong> {{ $pending['label'] }}</p>
    <p><strong>Entered address:</strong> {{ $original }}</p>
    <div class="border rounded p-3 mb-3">
        <strong>Verified address</strong>
        <p class="mb-2">{{ $pending['formatted_address'] }}</p>
        <div class="small text-body-secondary text-end" translate="no">Google Maps</div>
    </div>
    <p>Confirm that this is the actual physical location, including the correct unit number if applicable.</p>
    <div class="actions flex-wrap">
        <form method="post" action="{{ route('organizations.addresses.confirm', $organization) }}">
            @csrf
            <input type="hidden" name="confirmation_token" value="{{ $pending['token'] }}">
            <button class="btn btn-primary" type="submit">Confirm and save address</button>
        </form>
        <a class="btn" href="{{ $address ? route('organizations.addresses.edit', [$organization, $address]) : route('organizations.addresses.index', $organization) }}">Go back</a>
    </div>
    <p class="small text-body-secondary mt-3">Verification expires after 10 minutes.</p>
</div>
@endsection
