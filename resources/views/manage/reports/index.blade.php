@extends('layouts.app')

@section('title', 'Reports')
@section('noindex', '1')

@section('content')
    @php
        $isAdmin = auth()->user()->isAdmin();
    @endphp

    <div class="page-head rp-head">
        <div>
            <div class="eyebrow">{{ $isAdmin ? 'All chapters' : auth()->user()->chapter?->name }}</div>
            <h1>Reports</h1>
            <p class="rp-lead">
                Each report is a PDF built from live data, stamped with the date, time and who generated it, and recorded in the audit log.
                @unless ($isAdmin) Reports cover your chapter only. @endunless
            </p>
        </div>
    </div>

    {{-- Three report cards of equal height: what the report shows on top, its options and the button lined up along the bottom. --}}
    <div class="rp-grid">
        <section class="rp-card" aria-labelledby="r1">
            <header class="rp-card-head">
                <span class="rp-icon">@include('partials.icon', ['name' => 'chart'])</span>
                <h2 id="r1">Chapter Performance</h2>
                <span class="rp-tag">PDF</span>
            </header>
            <p class="rp-text">How each chapter is doing: tickets sold against capacity, revenue and turnout, with every event and its sub-events.</p>
            <ul class="rp-includes">
                <li>@include('partials.icon', ['name' => 'check'])Totals and fill rate per chapter</li>
                <li>@include('partials.icon', ['name' => 'check'])Event and sub-event breakdown</li>
                <li>@include('partials.icon', ['name' => 'check'])Attendance rate from gate scans</li>
            </ul>
            <form class="rp-form" method="GET" action="{{ route('manage.reports.chapter-performance') }}" data-download>
                @if ($isAdmin)
                    <label class="rp-field">
                        <span>Chapter</span>
                        <select name="chapter">
                            <option value="">All chapters</option>
                            @foreach ($chapters as $chapter)
                                <option value="{{ $chapter->id }}">{{ $chapter->name }}</option>
                            @endforeach
                        </select>
                    </label>
                @else
                    <p class="rp-scope">@include('partials.icon', ['name' => 'building']){{ auth()->user()->chapter?->name }}</p>
                @endif
                <button class="btn btn-primary btn-sm" type="submit">@include('partials.icon', ['name' => 'download'])Generate PDF</button>
            </form>
        </section>

        <section class="rp-card" aria-labelledby="r2">
            <header class="rp-card-head">
                <span class="rp-icon">@include('partials.icon', ['name' => 'users'])</span>
                <h2 id="r2">Event Attendance</h2>
                <span class="rp-tag">PDF</span>
            </header>
            <p class="rp-text">The attendance record for one event: every ticket holder, whether they were scanned in at the gate, and when.</p>
            <ul class="rp-includes">
                <li>@include('partials.icon', ['name' => 'check'])Checked in, not yet arrived, cancelled</li>
                <li>@include('partials.icon', ['name' => 'check'])Attendee list with check-in times</li>
                <li>@include('partials.icon', ['name' => 'check'])Attendance rate and ticket revenue</li>
            </ul>
            <form class="rp-form" method="GET" action="{{ route('manage.reports.event-attendance') }}" data-download>
                <label class="rp-field">
                    <span>Event</span>
                    <select name="event_id" required>
                        @forelse ($eventGroups as $groupLabel => $groupEvents)
                            <optgroup label="{{ $groupLabel }}">
                                @foreach ($groupEvents as $event)
                                    <option value="{{ $event->id }}">{{ $event->starts_at->format('M j, Y') }} · {{ \Illuminate\Support\Str::limit($event->title, 44) }}@if ($isAdmin) ({{ $event->chapter->code }})@endif</option>
                                @endforeach
                            </optgroup>
                        @empty
                            <option value="" disabled selected>No events yet</option>
                        @endforelse
                    </select>
                    @error('event_id') <em class="rp-error">{{ $message }}</em> @enderror
                </label>
                <button class="btn btn-primary btn-sm" type="submit" @disabled(empty($eventGroups))>@include('partials.icon', ['name' => 'download'])Generate PDF</button>
            </form>
        </section>

        <section class="rp-card" aria-labelledby="r3">
            <header class="rp-card-head">
                <span class="rp-icon">@include('partials.icon', ['name' => 'coins'])</span>
                <h2 id="r3">Registration and Revenue</h2>
                <span class="rp-tag">PDF</span>
            </header>
            <p class="rp-text">Ticket sales over a period you choose: new registrations, cancellations and income, grouped by chapter and event.</p>
            <ul class="rp-includes">
                <li>@include('partials.icon', ['name' => 'check'])Registrations made in the period</li>
                <li>@include('partials.icon', ['name' => 'check'])Cancellations in the period</li>
                <li>@include('partials.icon', ['name' => 'check'])Revenue per event and in total</li>
            </ul>
            <form class="rp-form" method="GET" action="{{ route('manage.reports.registration-revenue') }}" data-download>
                <div class="rp-dates">
                    <label class="rp-field">
                        <span>From</span>
                        <input type="date" name="from" value="{{ old('from', $defaultFrom) }}" required>
                        @error('from') <em class="rp-error">{{ $message }}</em> @enderror
                    </label>
                    <label class="rp-field">
                        <span>To</span>
                        <input type="date" name="to" value="{{ old('to', $defaultTo) }}" required>
                        @error('to') <em class="rp-error">{{ $message }}</em> @enderror
                    </label>
                </div>
                @if ($isAdmin)
                    <label class="rp-field">
                        <span>Chapter</span>
                        <select name="chapter">
                            <option value="">All chapters</option>
                            @foreach ($chapters as $chapter)
                                <option value="{{ $chapter->id }}">{{ $chapter->name }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <button class="btn btn-primary btn-sm" type="submit">@include('partials.icon', ['name' => 'download'])Generate PDF</button>
            </form>
        </section>
    </div>
@endsection
