@extends('layouts.app')

@section('title', 'Regional expos, summits and workshops')
@section('description', 'One account for every Global Trade Association event. Discover global expos, connect with industry leaders, register once and receive your QR entry pass.')

@push('head')
    <script type="application/ld+json">{!! json_encode([
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        'name' => 'Global Trade Association Events Manager (GTAV-M)',
        'url' => url('/'),
        'logo' => asset('images/og-image.jpg'),
        'contactPoint' => ['@type' => 'ContactPoint', 'contactType' => 'customer support', 'email' => 'events@gtavm.test'],
    ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endpush

@section('hero')
    <section class="hero">
        <div class="container hero-grid">
            <div class="hero-copy">
                <div class="eyebrow">Global Trade Association</div>
                <h1>One account. <em>Every</em> event. Endless opportunities.</h1>
                <p>Discover global expos, connect with industry leaders, and manage every event experience in one place. Register once, receive your QR entry pass, and keep your event essentials within reach.</p>
                <div class="actions">
                    <a class="btn btn-primary" href="{{ route('events.index') }}">Find your next event</a>
                    @guest
                        <a class="btn" href="{{ route('register') }}">Create an account</a>
                    @endguest
                </div>
                <div class="hero-stats">
                    <div><strong>{{ $upcomingCount }}</strong><span>upcoming events and sessions</span></div>
                    <div><strong>{{ $chapterCount }}</strong><span>regional chapters</span></div>
                </div>
            </div>
            <div class="hero-logo">
                <img src="{{ asset('images/logo.webp') }}" width="720" height="391" alt="GTAV-M emblem: a golden globe above the GTAV-M wordmark and a QR ticket" fetchpriority="high">
            </div>
        </div>
    </section>
@endsection

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">Coming up</div>
            <h2>Next events</h2>
        </div>
        <a class="link-icon" href="{{ route('events.index') }}">See all events @include('partials.icon', ['name' => 'arrow'])</a>
    </div>

    @if ($events->isEmpty())
        <div class="empty">No events are published yet. Check back soon.</div>
    @else
        @include('partials.event-feature', ['event' => $events->first()])

        @if ($events->count() > 1)
            <h3 class="agenda-heading">Also coming up</h3>
            <ol class="agenda">
                @foreach ($events->skip(1) as $event)
                    @include('partials.event-row', ['event' => $event])
                @endforeach
            </ol>
        @endif
    @endif
@endsection
