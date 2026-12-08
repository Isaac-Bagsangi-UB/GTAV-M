@extends('layouts.app')

@section('title', 'My certificates')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">Attendance</div>
            <h1>My certificates</h1>
            <p class="muted">A certificate is issued for every event you were checked in at, once the event has ended.</p>
        </div>
    </div>

    @if ($registrations->isEmpty())
        <div class="empty">
            @include('partials.icon', ['name' => 'star', 'class' => 'icon-lg'])
            No certificates yet. Attend an event and get your pass scanned at the gate to earn one.
        </div>
    @else
        <ol class="ticket-grid">
            @foreach ($registrations as $registration)
                @include('partials.pass-card', ['registration' => $registration])
            @endforeach
        </ol>
    @endif
@endsection
