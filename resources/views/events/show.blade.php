@extends('layouts.app')

@section('title', $event->title)
@section('description', Str::limit($event->typeLabel() . ' in ' . ($event->city ?: $event->venue) . ', ' . $event->starts_at->format('F j, Y') . '. ' . ($event->description ?? ''), 155))

@if ($event->status === 'published')
    @push('head')
        <script type="application/ld+json">{!! $structuredData !!}</script>
    @endpush
@else
    @section('noindex', '1')
@endif

@section('content')
    @php
        $state = $event->registrationState();
        $user = auth()->user();
        $isRegistered = $registration && $registration->isConfirmed();
    @endphp

    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => array_merge(
                $user?->hasRole('speaker') ? ['My assigned events' => route('speaker.events')] : ['Events' => route('events.index')],
                $event->parent ? [$event->parent->title => route('events.show', $event->parent)] : [],
                [$event->title => null]
            )])
            <h1>{{ $event->title }}</h1>
            <p class="muted small" style="margin-bottom:12px">{{ $event->chapter->name }}</p>
            <span class="badge badge-type">{{ $event->typeLabel() }}</span>
            <span class="badge badge-{{ $state }}">{{ $event->stateLabel() }}</span>
            @if ($event->status !== 'published')
                <span class="badge badge-phase-{{ $event->phase() }}">{{ $event->phaseLabel() }}@if ($event->status !== 'cancelled') (not public)@endif</span>
            @endif
        </div>
        @can('manage-event', $event)
            <a class="btn" href="{{ route('manage.events.show', $event) }}">@include('partials.icon', ['name' => 'edit'])Manage this event</a>
        @endcan
    </div>

    <figure class="event-hero">
        @include('partials.event-cover', ['event' => $event, 'variant' => 'hero', 'eager' => true])
        @if ($event->cover_path && $event->cover_credit)
            <figcaption class="muted small">{{ $event->cover_credit }}</figcaption>
        @endif
    </figure>

    <div class="split">
        <div>
            <div class="card">
                <h2>About this event</h2>
                <p>{!! nl2br(e($event->description ?: 'Details will be announced soon.')) !!}</p>

                <dl class="facts">
                    <dt>When</dt><dd>{{ $event->dateRange() }}</dd>
                    <dt>Where</dt><dd>{{ $event->venue }}@if ($event->city), {{ $event->city }}@endif</dd>
                    <dt>Registration window</dt>
                    <dd>{{ $event->registration_opens_at->format('M j, Y') }} to {{ $event->registration_closes_at->format('M j, Y g:i A') }}</dd>
                </dl>
            </div>

            <div class="card">
                <h2>Organizer</h2>
                @if ($event->organizer)
                    <p><strong>{{ $event->organizer->name }}</strong></p>
                    <p class="muted small">{{ $event->organizer->roleLabel() }}@if ($event->organizer->company) · {{ $event->organizer->company }}@endif</p>
                @else
                    <p class="muted">Organizer details will be announced soon.</p>
                @endif
            </div>

            <div class="card">
                <h2>Speakers</h2>
                @if ($event->speakers->isEmpty())
                    <p class="muted">Speaker details will be announced soon.</p>
                @else
                    <ul class="plain">
                        @foreach ($event->speakers as $speaker)
                            <li>
                                <div>
                                    <strong>{{ $speaker->name }}</strong>
                                    <div class="muted small">{{ $speaker->company }}</div>
                                </div>
                                <span class="muted small">{{ $speaker->pivot->topic }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            @if ($canSeeStaff)
            <div class="card">
                <h2>Event staff</h2>
                <p class="muted small">Visible to this event's managers and staff only.</p>
                @if ($event->staff->isEmpty())
                    <p class="muted">No gate staff assigned yet.</p>
                @else
                    <ul class="plain">
                        @foreach ($event->staff as $staffMember)
                            <li>
                                <div>
                                    <strong>{{ $staffMember->name }}</strong>
                                    <div class="muted small">{{ $staffMember->roleLabel() }}@if ($staffMember->company) · {{ $staffMember->company }}@endif</div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
            @endif

            @if ($event->children->isNotEmpty())
                <h2>Sessions inside this event</h2>
                <p class="muted">Workshops have their own seat limits and need a separate registration.</p>
                <ol class="agenda agenda-compact" style="margin-bottom:28px">
                    @foreach ($event->children as $child)
                        @include('partials.event-row', ['event' => $child->setRelation('chapter', $event->chapter)])
                    @endforeach
                </ol>
            @endif

            <div class="card" id="materials">
                <h2>Materials</h2>
                @if ($canAccessMaterials)
                    @if ($materials->isEmpty())
                        <p class="muted">Nothing has been uploaded yet.</p>
                    @else
                        <ul class="plain">
                            @foreach ($materials as $material)
                                <li>
                                    <div>
                                        <strong>{{ $material->title }}</strong>
                                        <div class="muted small">{{ $material->original_name }} · {{ $material->sizeLabel() }}</div>
                                    </div>
                                    <a class="btn btn-sm" data-download href="{{ route('materials.download', $material) }}" aria-label="Download {{ $material->title }}">@include('partials.icon', ['name' => 'download'])Download</a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @else
                    <p class="muted">
                        {{ $materialCount }} {{ Str::plural('file', $materialCount) }} available.
                        Materials unlock once your registration for this event is confirmed.
                    </p>
                @endif
            </div>
        </div>

        <aside>
            {{-- Guest speakers neither buy tickets nor reserve seats: they get the speaker card below instead. --}}
            @unless ($user?->hasRole('speaker'))
            <div class="card">
                @if ($event->starts_at->isFuture())
                    @php $untilStart = now()->diff($event->starts_at); @endphp
                    <div class="event-countdown" data-countdown="{{ $event->starts_at->toIso8601String() }}" role="timer" aria-label="Time until the event starts">
                        <div><strong data-unit="days">{{ $untilStart->days }}</strong><span>Days</span></div>
                        <div><strong data-unit="hours">{{ $untilStart->h }}</strong><span>Hours</span></div>
                        <div><strong data-unit="minutes">{{ $untilStart->i }}</strong><span>Min</span></div>
                        <div><strong data-unit="seconds">{{ $untilStart->s }}</strong><span>Sec</span></div>
                    </div>
                @endif
                <div class="price" style="font-size:1.8rem">{{ $event->priceLabel() }}</div>
                <p class="muted small">per attendee</p>

                <div class="meter {{ $event->fillPercent() >= 85 ? 'hot' : '' }}" data-seats-meter><span style="width: {{ $event->fillPercent() }}%"></span></div>
                <p class="small" style="margin-top:6px" @if ($event->isPublic()) data-live-seats="{{ $event->id }}" @endif>
                    <strong data-seats-left>{{ number_format($event->seatsLeft()) }}</strong> of {{ number_format($event->capacity) }} seats left
                </p>

                @if ($event->status === 'cancelled')
                    <div class="flash flash-error" role="note" style="margin-bottom:12px">
                        <strong>This event was cancelled.</strong> {{ $event->cancellation_reason }}
                    </div>
                @endif
                @if ($registration?->isPending() && $event->status !== 'cancelled')
                    <div class="signal-inline signal-pending" role="status" data-pending-registration="{{ route('registrations.status', $registration) }}">
                        @include('partials.icon', ['name' => 'clock'])
                        <div>
                            <strong>Payment awaiting verification</strong>
                            <p>Your seat is held. Reference <span class="mono">{{ $registration->reference_code }}</span>; your entry pass is issued as soon as the payment is checked.</p>
                        </div>
                    </div>
                    <p class="small" style="margin-top:10px"><a href="{{ route('registrations.index') }}">Go to my passes</a></p>
                @elseif ($isRegistered && $event->status !== 'cancelled')
                    <div class="flash flash-success" style="margin-bottom:12px">
                        You are registered. Reference <strong class="mono">{{ $registration->reference_code }}</strong>
                    </div>
                    <a class="btn btn-primary" data-download href="{{ route('registrations.pass', $registration) }}">@include('partials.icon', ['name' => 'download'])Download entry pass (PDF)</a>
                    <p class="small" style="margin-top:10px"><a href="{{ route('registrations.index') }}">Go to my passes</a></p>
                @elseif (! $user)
                    @if ($state === 'open')
                        <a class="btn btn-primary" href="{{ route('login') }}">Log in to register</a>
                        <p class="small" style="margin-top:10px">No account yet? <a href="{{ route('register') }}">Create one</a></p>
                    @else
                        <button class="btn" disabled>{{ $event->stateLabel() }}</button>
                    @endif
                @elseif ($user->hasRole('attendee'))
                    @if ($state === 'open')
                        <form method="POST" action="{{ route('registrations.store', $event) }}" class="register-form" data-busy-label="Registering…">
                            @csrf
                            @if ((float) $event->ticket_price > 0)
                                {{-- Payment is made outside the site; staff check the reference before the ticket is issued. --}}
                                <fieldset class="payment-fields">
                                    <legend>How did you pay?</legend>
                                    @foreach (\App\Models\Registration::PAYMENT_METHODS as $value => $label)
                                        <label class="choice">
                                            <input type="radio" name="payment_method" value="{{ $value }}" required @checked(old('payment_method', 'bank_transfer') === $value)>
                                            <span>{{ $label }}</span>
                                        </label>
                                    @endforeach
                                    @error('payment_method')<p class="error" id="payment-method-error">{{ $message }}</p>@enderror
                                    <label for="payment_reference">Transfer or purchase order reference</label>
                                    <input id="payment_reference" name="payment_reference" type="text" maxlength="120" required autocomplete="off"
                                           value="{{ old('payment_reference') }}" class="mono" placeholder="e.g. TRX-20261208-4471"
                                           aria-describedby="payment-reference-help @error('payment_reference') payment-reference-error @enderror" @error('payment_reference') aria-invalid="true" @enderror>
                                    <p class="muted small" id="payment-reference-help">Your seat is held at once. The ticket is issued when the chapter has checked the payment, usually within one working day.</p>
                                    @error('payment_reference')<p class="error" id="payment-reference-error">{{ $message }}</p>@enderror
                                </fieldset>
                            @endif
                            <button class="btn btn-primary" type="submit">@include('partials.icon', ['name' => 'ticket'])Register for {{ $event->priceLabel() }}</button>
                        </form>
                        <p class="muted small" style="margin-top:10px">Registration closes {{ $event->registration_closes_at->format('M j, g:i A') }}.</p>
                    @else
                        <button class="btn" disabled>{{ $event->stateLabel() }}</button>
                        @if ($state === 'not_open')
                            <p class="muted small" style="margin-top:10px">Opens {{ $event->registration_opens_at->format('M j, Y g:i A') }}.</p>
                        @elseif ($state === 'full')
                            <p class="muted small" style="margin-top:10px">This event reached its maximum headcount.</p>
                        @endif
                    @endif
                @else
                    <p class="muted small">Registration is for attendee accounts. You are signed in as {{ $user->roleLabel() }}.</p>
                @endif
                @php
                    $calendarDates = $event->starts_at->copy()->utc()->format('Ymd\THis\Z').'/'.$event->ends_at->copy()->utc()->format('Ymd\THis\Z');
                    $calendarPlace = $event->venue.($event->city ? ', '.$event->city : '');
                @endphp
                <div class="event-actions"
                     data-event-title="{{ $event->title }}"
                     data-event-start="{{ $event->starts_at->copy()->utc()->format('Ymd\THis\Z') }}"
                     data-event-end="{{ $event->ends_at->copy()->utc()->format('Ymd\THis\Z') }}"
                     data-event-place="{{ $calendarPlace }}"
                     data-event-url="{{ route('events.show', $event) }}">
                    <a class="btn btn-sm" target="_blank" rel="noopener" href="https://calendar.google.com/calendar/render?{{ http_build_query(['action' => 'TEMPLATE', 'text' => $event->title, 'dates' => $calendarDates, 'location' => $calendarPlace, 'details' => route('events.show', $event)]) }}">
                        @include('partials.icon', ['name' => 'calendar']) Google Calendar
                    </a>
                    <button class="btn btn-sm" type="button" data-calendar-file hidden>@include('partials.icon', ['name' => 'calendar']) Outlook / Apple (.ics)</button>
                    <button class="btn btn-sm" type="button" data-share hidden><span data-share-label>Share event</span></button>
                </div>
            </div>
            @endunless

            @php
                $callOpen = $event->acceptsSpeakerProposals();
                $isSpeakerAccount = $user?->hasRole('speaker') ?? false;
                $proposalErrors = $errors->getBag('proposal');
            @endphp
            @if ($isSpeakerAccount && ($speakerStatus === 'confirmed' || $speakerStatus === 'invited' || $proposal || $callOpen))
                <div @class(['card', 'speak-card', 'is-first' => true]) id="speak">
                    <h2>@include('partials.icon', ['name' => 'mic'])Speak at this event</h2>
                    @if ($speakerStatus === 'confirmed')
                        <p class="small">You are on the programme for this event.</p>
                        <a class="btn btn-sm" href="{{ route('speaker.sessions.show', $event) }}">Open my session</a>
                    @elseif ($speakerStatus === 'invited')
                        @if ($replyBlocker = $event->speakerReplyBlocker())
                            <p class="small muted">You were invited to speak, but the invitation can no longer be answered: {{ lcfirst($replyBlocker) }}</p>
                        @else
                            <p class="small">The organisers invited you to speak. Accept to join the programme.</p>
                            <div class="row-actions">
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
                        @endif
                    @elseif ($proposal && $proposal->status !== 'withdrawn')
                        <p class="small">Your proposal <strong>“{{ $proposal->topic }}”</strong> <span class="badge badge-proposal-{{ $proposal->status }}">{{ $proposal->statusLabel() }}</span></p>
                        @if ($proposal->status === 'declined' && $proposal->decision_note)
                            <p class="small muted">Note from the organisers: {{ $proposal->decision_note }}</p>
                        @endif
                        @if ($proposal->isPending())
                            <p class="small muted">Sent {{ $proposal->created_at->diffForHumans() }}. You will be notified of the decision.</p>
                            <form method="POST" action="{{ route('speaker.proposals.withdraw', $proposal) }}" data-confirm="Withdraw your proposal “{{ $proposal->topic }}”?" data-confirm-action="Withdraw proposal">
                                @csrf
                                <button class="btn btn-ghost btn-sm" type="submit">Withdraw proposal</button>
                            </form>
                        @endif
                    @elseif ($callOpen)
                        <p class="small">This event has a call for speakers open{{ $event->speaker_proposals_close_at ? ' until '.$event->speaker_proposals_close_at->format('M j, Y g:i A') : '' }}. The chapter reviews every proposal.</p>
                        <details class="speak-apply" @if ($proposalErrors->any()) open @endif>
                            <summary class="btn btn-primary btn-sm">@include('partials.icon', ['name' => 'mic'])Apply to speak</summary>
                            <form method="POST" action="{{ route('speaker.proposals.store', $event) }}" class="speak-form">
                                @csrf
                                <div class="field">
                                    <label for="proposal-topic">Session topic</label>
                                    <input id="proposal-topic" name="topic" maxlength="160" required value="{{ old('topic') }}" @if ($proposalErrors->has('topic')) aria-invalid="true" aria-describedby="proposal-topic-error" @endif>
                                    @if ($proposalErrors->has('topic'))<div class="error" id="proposal-topic-error">{{ $proposalErrors->first('topic') }}</div>@endif
                                </div>
                                <div class="field">
                                    <label for="proposal-summary">Summary</label>
                                    <textarea id="proposal-summary" name="summary" rows="4" maxlength="2000" required aria-describedby="proposal-summary-help @if ($proposalErrors->has('summary')) proposal-summary-error @endif" @if ($proposalErrors->has('summary')) aria-invalid="true" @endif>{{ old('summary') }}</textarea>
                                    <span class="muted small" id="proposal-summary-help">What the audience will learn, in a few sentences.</span>
                                    @if ($proposalErrors->has('summary'))<div class="error" id="proposal-summary-error">{{ $proposalErrors->first('summary') }}</div>@endif
                                </div>
                                <div class="field">
                                    <label for="proposal-experience">Your experience (optional)</label>
                                    <textarea id="proposal-experience" name="experience" rows="2" maxlength="1000">{{ old('experience') }}</textarea>
                                    @if ($proposalErrors->has('experience'))<div class="error">{{ $proposalErrors->first('experience') }}</div>@endif
                                </div>
                                <div class="field">
                                    <label for="proposal-link">Link to past talks or profile (optional)</label>
                                    <input id="proposal-link" name="link" type="url" maxlength="255" placeholder="https://" value="{{ old('link') }}" @if ($proposalErrors->has('link')) aria-invalid="true" aria-describedby="proposal-link-error" @endif>
                                    @if ($proposalErrors->has('link'))<div class="error" id="proposal-link-error">{{ $proposalErrors->first('link') }}</div>@endif
                                </div>
                                <button class="btn btn-primary btn-sm" type="submit">Send proposal</button>
                            </form>
                        </details>
                    @endif
                </div>
            @elseif (! $user && $callOpen)
                <div class="card speak-card">
                    <h2>@include('partials.icon', ['name' => 'mic'])Call for speakers</h2>
                    <p class="small">This event is taking speaker proposals{{ $event->speaker_proposals_close_at ? ' until '.$event->speaker_proposals_close_at->format('M j, Y') : '' }}.</p>
                    <p class="small"><a href="{{ route('register') }}">Create a guest speaker account</a> or <a href="{{ route('login') }}">log in</a> to apply.</p>
                </div>
            @endif
        </aside>
    </div>
@endsection
