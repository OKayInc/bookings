@extends('layouts.app')
@section('title', 'Edit physical address')
@section('content')
<div class="card" style="max-width:800px">
    <h1>Edit address — {{ $organization->name }}</h1>
    <p class="muted">Changes will only replace the saved address after verification and confirmation.</p>
    @include('organizations.addresses.form')
    <div class="mt-3"><a href="{{ route('organizations.addresses.index', $organization) }}">Back to addresses</a></div>
</div>
@endsection
