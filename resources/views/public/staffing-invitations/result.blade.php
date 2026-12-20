@extends('layouts.public')
@section('title', 'Invitation response')
@section('content')
<div class="card"><h1>{{ $invitation->status === 'accepted' ? 'You are assigned' : 'Response recorded' }}</h1><p>{{ $invitation->status === 'accepted' ? 'Your acceptance has been recorded and you are assigned to this appointment. Thank you.' : 'The business has been informed that you cannot attend.' }}</p></div>
@endsection
