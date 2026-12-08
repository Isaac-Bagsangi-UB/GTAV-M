@extends('layouts.app')

@section('title', 'Gate operations')
@section('noindex', '1')

@section('content')
    <div class="gate" id="scanner"
        @if ($event && $canScan) data-event-id="{{ $event->id }}"
             data-scan-url="{{ route('gate.scan') }}"
             data-search-url="{{ route('gate.search') }}"
             data-attendance-url="{{ route('gate.attendance') }}" @endif>

        <header class="gate-head">
            <div>
                <p class="eyebrow">Venue gate staff</p>
                <h1>Gate Operations</h1>
            </div>
            {{-- Server connection: scanning is only possible while the server answers; there is no offline admission. --}}
            <p class="gate-conn" data-gate-conn data-state="checking" role="status" aria-live="polite">
                <span class="gate-conn-dot" aria-hidden="true"></span><span data-gate-conn-text>Checking connection…</span>
            </p>
        </header>

        @if (! $event)
            <div class="gate-panel gate-empty">
                @include('partials.icon', ['name' => 'calendar', 'class' => 'icon-lg'])
                <h2>No assigned events</h2>
                <p class="muted">You are not assigned to any event that is on now or coming up. Your chapter manager assigns gate staff to each event.</p>
            </div>
        @else
            <section class="gate-panel gate-event" aria-labelledby="gate-event-title">
                <div class="gate-event-main">
                    <p class="eyebrow">Scanning for</p>
                    <h2 id="gate-event-title">{{ $event->title }}</h2>
                    <ul class="gate-event-meta">
                        <li>@include('partials.icon', ['name' => 'calendar'])<span>{{ $event->dateRange() }} · {{ $event->starts_at->format('g:i A') }}–{{ $event->ends_at->format('g:i A') }}</span></li>
                        <li>@include('partials.icon', ['name' => 'pin'])<span>{{ $event->venue }}{{ $event->city ? ', '.$event->city : '' }}</span></li>
                        <li>@include('partials.icon', ['name' => 'scan'])<span>This scanner: <strong data-gate-device-label>Web scanner</strong> <button class="link-button" type="button" data-gate-device-edit>Rename</button></span></li>
                    </ul>
                </div>
                <div class="gate-event-side">
                    <span @class(['gate-admission', 'is-'.$event->admissionState()])>
                        @include('partials.icon', ['name' => $canScan ? 'check' : 'clock'])
                        {{ $event->admissionLabel() }}
                    </span>
                    @if ($eventCount > 1)
                        <a class="btn btn-sm" href="{{ route('gate.events') }}">@include('partials.icon', ['name' => 'refresh'])Change event</a>
                    @endif
                </div>
            </section>

            <section class="gate-stats" aria-label="Live entry figures" data-gate-channel="{{ $event->id }}">
                <div class="gate-stat is-ok"><span class="gate-stat-label">@include('partials.icon', ['name' => 'check'])Admitted</span><strong id="stat-in" data-stat="checked_in">{{ number_format($attendance['checked_in']) }}</strong><span class="gate-stat-note">unique entries</span></div>
                <div class="gate-stat is-warn"><span class="gate-stat-label">@include('partials.icon', ['name' => 'refresh'])Duplicates</span><strong data-stat="duplicates">{{ number_format($attendance['duplicates']) }}</strong><span class="gate-stat-note">repeat scans refused</span></div>
                <div class="gate-stat is-bad"><span class="gate-stat-label">@include('partials.icon', ['name' => 'close'])Invalid</span><strong data-stat="invalid">{{ number_format($attendance['invalid']) }}</strong><span class="gate-stat-note">unknown codes</span></div>
                <div class="gate-stat is-bad"><span class="gate-stat-label">@include('partials.icon', ['name' => 'alert'])Other refusals</span><strong data-stat="rejected">{{ number_format($attendance['rejected']) }}</strong><span class="gate-stat-note">voided, wrong event, timing</span></div>
                @if ($attendance['capacity_left'] !== null)
                    <div class="gate-stat"><span class="gate-stat-label">@include('partials.icon', ['name' => 'users'])Capacity left</span><strong data-stat="capacity_left">{{ number_format($attendance['capacity_left']) }}</strong><span class="gate-stat-note">of {{ number_format($attendance['capacity']) }}</span></div>
                @endif
            </section>

            <div class="gate-grid">
                <section class="gate-panel gate-scan" aria-labelledby="gate-scan-title">
                    <h2 id="gate-scan-title" class="sr-only">QR scanner</h2>
                    <div id="result" class="scan-result" role="status" aria-live="assertive" aria-atomic="true">
                        @if ($canScan)
                            <div class="verdict">READY TO SCAN</div>
                            <div class="detail">Open the camera, then hold the QR code on the guest's pass inside the square.</div>
                        @else
                            <div class="verdict">SCANNING CLOSED</div>
                            <div class="detail">{{ match ($event->admissionState()) { 'not_yet' => 'Admission opens at '.$event->admissionOpensAt()->format('g:i A, M j').'.', 'cancelled' => 'This event was cancelled. No ticket is valid.', default => 'Admission for this event has closed.' } }}</div>
                        @endif
                    </div>

                    @if ($canScan)
                        <div class="gate-camera" data-camera-state="off">
                            <div id="reader" class="gate-reader" aria-label="Camera view"></div>
                            <div class="gate-frame" aria-hidden="true"><span></span></div>
                            <div class="gate-camera-off" data-camera-placeholder>
                                @include('partials.icon', ['name' => 'scan', 'class' => 'icon-lg'])
                                <p>Camera is off</p>
                            </div>
                        </div>
                        <div class="gate-camera-controls">
                            <button class="btn btn-primary gate-camera-toggle" type="button" id="camera-toggle">@include('partials.icon', ['name' => 'scan'])<span>Open camera</span></button>
                            <label class="gate-camera-select" hidden>
                                <span class="sr-only">Camera</span>
                                <select id="camera-select" aria-label="Choose camera"></select>
                            </label>
                        </div>
                        <p id="camera-note" class="muted small gate-note" aria-live="polite">The camera starts when you press Open camera. On first use, allow camera access.</p>
                    @endif
                </section>

                <div class="gate-side">
                    @if ($canScan)
                        <section class="gate-panel" aria-labelledby="gate-search-title">
                            <h2 id="gate-search-title" class="gate-h">Manual search</h2>
                            <p class="muted small">When a code will not scan: search by name, company or ticket reference. A full reference (EX-…) is checked straight away.</p>
                            <form id="manual-form" class="manual" autocomplete="off" data-no-loading>
                                <label class="sr-only" for="manual-code">Attendee name or ticket reference</label>
                                <input id="manual-code" name="code" placeholder="Name or EX-XXXXXXXX" maxlength="64" autocapitalize="characters" spellcheck="false">
                                <button class="btn btn-primary" type="submit" id="manual-find">@include('partials.icon', ['name' => 'search'])Find</button>
                            </form>
                            <div id="matches" aria-live="polite"></div>
                        </section>
                    @endif

                    <section class="gate-panel" aria-labelledby="gate-activity-title">
                        <div class="activity-head">
                            <h2 id="gate-activity-title" class="gate-h">Your recent scans</h2>
                        </div>
                        <ul class="activity" id="recent">
                            @forelse ($activity as $row)
                                @include('gate.partials.activity-row', ['row' => $row])
                            @empty
                                <li class="activity-empty" id="recent-empty">No scans yet from you for this event.</li>
                            @endforelse
                        </ul>
                    </section>

                    <section class="gate-panel gate-help" aria-labelledby="gate-help-title">
                        <h2 id="gate-help-title" class="gate-h">Need a supervisor?</h2>
                        @forelse ($supervisors as $supervisor)
                            <p class="small"><strong>{{ $supervisor['name'] }}</strong> · <a href="mailto:{{ $supervisor['email'] }}">{{ $supervisor['email'] }}</a></p>
                        @empty
                            <p class="small muted">Contact the events team through the <a href="{{ route('contact') }}">contact page</a>.</p>
                        @endforelse
                    </section>
                </div>
            </div>
        @endif
    </div>
@endsection

@if ($event && $canScan)
    @push('scripts')
        <script src="{{ asset('js/vendor/html5-qrcode.min.js') }}" defer></script>
        <script src="{{ asset('js/scanner.js') }}?v=8" defer></script>
    @endpush
@endif
