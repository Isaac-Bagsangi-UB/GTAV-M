@extends('layouts.app')

@section('title', 'My certificates')
@section('noindex', '1')

@section('content')
    <div class="att-head sp-head">
        <div>
            <p class="eyebrow">Speaker portal</p>
            <h1>My certificates</h1>
            <p class="muted">A certificate of appreciation is issued for each event you spoke at, once it has taken place.@if ($certificates->total()) You have {{ $certificates->total() }}.@endif</p>
        </div>
    </div>

    @if ($certificates->isEmpty())
        <div class="att-panel att-empty">
            @include('partials.icon', ['name' => 'star', 'class' => 'icon-lg'])
            <p>No certificates yet.</p>
            @if ($upcomingCount)
                <p class="small">You have {{ $upcomingCount }} upcoming {{ \Illuminate\Support\Str::plural('session', $upcomingCount) }}; each certificate is ready the day the event ends.</p>
            @endif
        </div>
    @else
        <ul class="sp-certs">
            @foreach ($certificates as $event)
                <li class="att-panel sp-cert">
                    <span class="sp-cert-icon" aria-hidden="true">@include('partials.icon', ['name' => 'star'])</span>
                    <div class="sp-cert-main">
                        <h2>Certificate of Appreciation</h2>
                        <p>{{ $event->title }}@if ($event->parent) <span class="muted small">· part of {{ $event->parent->title }}</span>@endif</p>
                        <p class="muted small">{{ $event->pivot->topic ?: 'Guest speaker' }} · Issued {{ $event->ends_at->format('M j, Y') }} · <span class="mono">SPK-{{ $event->id }}-{{ auth()->id() }}</span></p>
                    </div>
                    <span class="badge badge-speaker-confirmed">Issued</span>
                    <a class="btn btn-primary btn-sm" data-download href="{{ route('speaker.certificate', $event) }}" aria-label="Download the certificate for {{ $event->title }}">@include('partials.icon', ['name' => 'download'])Download PDF</a>
                </li>
            @endforeach
        </ul>
        <div class="sp-pager">{{ $certificates->links() }}</div>
    @endif
@endsection
