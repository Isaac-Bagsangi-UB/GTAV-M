@extends('layouts.app')

@section('title', ($assignment->topic ?: $event->title).' · My session')
@section('noindex', '1')

@php
    $invited = $assignment->status === 'invited';
    $cancelled = $event->status === 'cancelled';
@endphp

@section('content')
    <div class="att-head sp-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => ['My sessions' => route('speaker.sessions'), $event->title => null]])
            <p class="eyebrow">{{ $event->typeLabel() }} · {{ $event->chapter->name }}</p>
            <h1>{{ $assignment->topic ?: 'Your session at '.$event->title }}</h1>
            <p class="muted">{{ $event->title }}@if ($event->parent) · part of {{ $event->parent->title }}@endif</p>
        </div>
        <div class="sp-head-badges">
            @if ($cancelled)
                <span class="badge badge-speaker-declined">Event cancelled</span>
            @elseif ($invited)
                <span class="badge badge-speaker-invited">Invitation awaiting your reply</span>
            @else
                <span class="badge badge-speaker-confirmed">Confirmed speaker</span>
            @endif
            <span class="badge badge-phase-{{ $event->phase() }}">{{ $event->phaseLabel() }}</span>
        </div>
    </div>

    @if ($cancelled)
        <div class="signal-inline signal-critical" role="note">
            @include('partials.icon', ['name' => 'alert'])
            <div>
                <strong>This event was cancelled</strong>
                <p>{{ $event->cancellation_reason }} Your speaking engagement is no longer active. Your assignment and any files you sent are kept for the record.</p>
            </div>
        </div>
    @elseif ($invited)
        <div class="signal-inline signal-pending sp-invite" role="note">
            @include('partials.icon', ['name' => 'mic'])
            <div>
                <strong>You are invited to speak at this event</strong>
                <p>Accept to join the programme. You can upload materials once you have accepted.</p>
                <div class="row-actions sp-invite-actions">
                    <form method="POST" action="{{ route('speaker.invitations.accept', $event) }}">
                        @csrf
                        <button class="btn btn-primary btn-sm" type="submit">@include('partials.icon', ['name' => 'check'])Accept invitation</button>
                    </form>
                    <details class="row-reject">
                        <summary class="btn btn-ghost btn-sm">Decline</summary>
                        <form method="POST" action="{{ route('speaker.invitations.decline', $event) }}" class="row-reject-form">
                            @csrf
                            <label for="decline-note">Note for the organisers (optional)</label>
                            <textarea id="decline-note" name="response_note" rows="2" maxlength="500"></textarea>
                            <button class="btn btn-danger btn-sm" type="submit">Decline invitation</button>
                        </form>
                    </details>
                </div>
            </div>
        </div>
    @endif

    <div class="att-grid sp-session-grid">
        <section class="att-panel" aria-labelledby="sp-details-title">
            <div class="att-panel-head"><h2 id="sp-details-title">Session details</h2></div>
            <dl class="sp-facts">
                <div><dt>Session</dt><dd>{{ $assignment->topic ?: 'Topic to be confirmed by the organisers' }}</dd></div>
                <div><dt>When</dt><dd>{{ $assignment->slotLabel($event) }}</dd></div>
                <div><dt>Where</dt><dd>{{ $assignment->placeLabel($event) }}</dd></div>
                <div><dt>Event</dt><dd><a href="{{ route('events.show', $event) }}">{{ $event->title }}</a> · {{ $event->dateRange() }}</dd></div>
                <div><dt>Audience</dt><dd>{{ number_format($event->confirmed_registrations_count) }} registered of {{ number_format($event->capacity) }} seats</dd></div>
                <div><dt>Materials due</dt><dd>{{ $assignment->materials_due_at ? $assignment->materials_due_at->format('D, M j, Y g:i A').($assignment->materialsDeadlinePassed() ? ' (passed)' : '') : 'No deadline set: until the event ends' }}</dd></div>
            </dl>
            <div class="sp-instructions-box">
                <h3>Instructions from the organisers</h3>
                @if ($assignment->instructions)
                    <p>{{ $assignment->instructions }}</p>
                @else
                    <p class="muted">No instructions yet. The organisers add arrival times, AV setup and format notes here.</p>
                @endif
            </div>
            @if ($event->description)
                <div class="sp-instructions-box">
                    <h3>About the event</h3>
                    <p>{{ \Illuminate\Support\Str::limit($event->description, 400) }}</p>
                </div>
            @endif
        </section>

        <aside class="att-panel sp-contact" aria-labelledby="sp-contact-title">
            <div class="att-panel-head"><h2 id="sp-contact-title">Organisers</h2></div>
            @forelse ($organisers as $organiser)
                <p class="small"><strong>{{ $organiser->name }}</strong><br><a href="mailto:{{ $organiser->email }}?subject={{ rawurlencode('Speaker session: '.$event->title) }}">{{ $organiser->email }}</a></p>
            @empty
                <p class="small muted">Contact the events team through the <a href="{{ route('contact') }}">contact page</a>.</p>
            @endforelse
            @if ($certificateReady)
                <a class="btn btn-primary btn-sm" data-download href="{{ route('speaker.certificate', $event) }}">@include('partials.icon', ['name' => 'download'])Speaker certificate</a>
            @endif
        </aside>
    </div>

    @unless ($invited)
        <section class="att-panel sp-section" id="materials" aria-labelledby="sp-files-title">
            <div class="att-panel-head"><h2 id="sp-files-title">Your materials</h2></div>
            @if ($myMaterials->isEmpty())
                <p class="muted small">You have not submitted any files for this session.</p>
            @else
                <ul class="sp-files">
                    @foreach ($myMaterials as $material)
                        @include('speaker.partials.material-row', ['material' => $material->setRelation('event', $event), 'locked' => $uploadBlocker])
                    @endforeach
                </ul>
            @endif

            @if ($uploadBlocker)
                <p class="sp-note">{{ $uploadBlocker }}</p>
            @else
                <h3 class="sp-subhead">Submit a file</h3>
                @include('speaker.partials.upload-form', ['event' => $event])
            @endif
        </section>

        @if ($resources->isNotEmpty())
            <section class="att-panel sp-section" aria-labelledby="sp-resources-title">
                <div class="att-panel-head"><h2 id="sp-resources-title">Event resources</h2></div>
                <p class="muted small">Published files for this event from the organisers and other speakers.</p>
                <ul class="att-files">
                    @foreach ($resources as $resource)
                        <li>
                            @include('partials.icon', ['name' => 'file'])
                            <span class="att-list-text">
                                <a data-download href="{{ route('materials.download', $resource) }}">{{ $resource->title }}</a>
                                <span class="muted small">{{ $resource->typeLabel() }} · {{ $resource->sizeLabel() }} · {{ $resource->uploader?->name }}</span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endunless
@endsection
