@extends('layouts.app')

@section('title', 'My tickets')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">Entry passes</div>
            <h1>My tickets</h1>
            <p class="muted">Valid tickets for events still ahead. Show the QR code on the pass at the venue gate.</p>
        </div>
        <a class="btn btn-sm" href="{{ route('registrations.index', ['show' => 'all']) }}">All registrations</a>
    </div>

    @if ($pending > 0)
        <div class="signal-inline signal-pending" role="note">
            @include('partials.icon', ['name' => 'clock'])
            <div><strong>{{ $pending }} {{ Str::plural('payment', $pending) }} awaiting verification</strong><p>The ticket appears here as soon as the payment is checked.</p></div>
        </div>
    @endif

    @if ($registrations->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'ticket', 'class' => 'icon-lg'])
            You have no valid tickets right now.
            <br><a href="{{ route('events.index') }}">Browse the catalog</a>
        </div>
    @else
        <ol class="ticket-grid">
            @foreach ($registrations as $registration)
                @include('partials.pass-card', ['registration' => $registration])
            @endforeach
        </ol>
    @endif
@endsection
