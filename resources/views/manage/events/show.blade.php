@extends('layouts.app')

@section('title', $event->title)
@section('noindex', '1')

@section('content')
    @php
        $subRevenue = $children->sum(fn ($c) => (float) $c->revenue);
        $subTickets = $children->sum('confirmed_registrations_count');
    @endphp

    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => array_merge(
                ['Events' => route('manage.events.index')],
                $event->parent ? [$event->parent->title => route('manage.events.show', $event->parent)] : [],
                [$event->title => null]
            )])
            <h1>{{ $event->title }}</h1>
            <span class="badge badge-type">{{ $event->typeLabel() }}</span>
            <span class="badge badge-pub-{{ $event->publicationStatus() }}" title="Publication status">{{ $event->publicationLabel() }}</span>
            <span class="badge badge-phase-{{ $event->phase() }}" title="Lifecycle stage">{{ $event->phaseLabel() }}</span>
            <div class="muted small" style="margin-top:8px">{{ $event->chapter->name }} · {{ $event->dateRange() }} · {{ $event->venue }}@if ($event->city), {{ $event->city }}@endif</div>
        </div>
        <div class="actions">
            <a class="btn" href="{{ route('events.show', $event) }}">@include('partials.icon', ['name' => 'eye'])Public page</a>
            @if ($editBlocker)
                <button class="btn" type="button" disabled aria-describedby="edit-blocked">@include('partials.icon', ['name' => 'lock'])Read-only</button>
                <span id="edit-blocked" class="sr-only">{{ $editBlocker }}</span>
            @else
                <a class="btn btn-primary" href="{{ route('manage.events.edit', $event) }}">@include('partials.icon', ['name' => 'edit'])Edit event</a>
            @endif
        </div>
    </div>

    <div class="stat-grid">
        <div class="stat accent">
            <div class="stat-label">Revenue</div>
            <div class="stat-value">${{ number_format((float) $event->revenue, 0) }}</div>
            @if ($children->isNotEmpty())
                <div class="stat-note">${{ number_format((float) $event->revenue + $subRevenue, 0) }} with sub-events</div>
            @endif
        </div>
        <div class="stat">
            <div class="stat-label">Tickets</div>
            <div class="stat-value">{{ number_format($event->confirmed_registrations_count) }}</div>
            <div class="stat-note">of {{ number_format($event->capacity) }} · {{ number_format($event->seatsLeft()) }} left</div>
        </div>
        <div class="stat teal">
            <div class="stat-label">Checked in</div>
            <div class="stat-value">{{ number_format($event->checked_in_count) }}</div>
            <div class="stat-note">
                {{ $event->confirmed_registrations_count > 0 ? round($event->checked_in_count / $event->confirmed_registrations_count * 100) : 0 }}% of ticket holders
            </div>
        </div>
        <div class="stat">
            <div class="stat-label">Registration cutoff</div>
            <div class="stat-value" style="font-size:1.25rem">{{ $event->registration_closes_at->format('M j, Y') }}</div>
            <div class="stat-note">{{ $event->registration_closes_at->format('g:i A') }}</div>
        </div>
    </div>

    @include('manage.events.lifecycle')

    @if (! $event->parent_id)
        <div class="page-head" style="margin-bottom:10px">
            <h2>Sub-events</h2>
            @unless ($editBlocker)
                <a class="btn btn-sm" href="{{ route('manage.events.create', ['parent' => $event->id]) }}">@include('partials.icon', ['name' => 'plus'])Add sub-event</a>
            @endunless
        </div>
        @if ($children->isEmpty())
            <div class="empty" style="margin-bottom:20px">No workshops or sessions inside this event yet.</div>
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Session</th><th>Starts</th><th>Status</th><th class="num">Tickets</th><th class="num">Checked in</th><th class="num">Revenue</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($children as $child)
                            <tr>
                                <td><a href="{{ route('manage.events.show', $child) }}"><strong>{{ $child->title }}</strong></a></td>
                                <td class="nowrap">{{ $child->starts_at->format('M j, g:i A') }}</td>
                                <td><span class="badge badge-phase-{{ $child->phase() }}">{{ $child->phaseLabel() }}</span></td>
                                <td class="num">{{ $child->confirmed_registrations_count }} / {{ $child->capacity }}</td>
                                <td class="num">{{ $child->checked_in_count }}</td>
                                <td class="num">${{ number_format((float) $child->revenue, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr><td colspan="3">Sub-event total</td><td class="num">{{ $subTickets }}</td><td></td><td class="num">${{ number_format($subRevenue, 2) }}</td></tr>
                    </tfoot>
                </table>
            </div>
        @endif
    @endif

    <div class="grid grid-2">
        <div class="card" id="speakers">
            <h2>Speakers</h2>
            <p class="muted small">Invited speakers join the programme once they accept.</p>
            @if ($event->speakerInvitations->isEmpty())
                <p class="muted">No speakers invited yet.</p>
            @else
                <ul class="plain speaker-list">
                    @foreach ($event->speakerInvitations->sortBy(fn ($s) => [$s->pivot->status === 'confirmed' ? 0 : ($s->pivot->status === 'invited' ? 1 : 2), $s->name]) as $speaker)
                        @php $speakerStatus = $speaker->pivot->status; @endphp
                        <li>
                            <div>
                                <strong>{{ $speaker->name }}</strong>
                                <span class="badge badge-speaker-{{ $speakerStatus }}">{{ ['confirmed' => 'Confirmed', 'invited' => 'Awaiting reply', 'declined' => 'Declined'][$speakerStatus] ?? $speakerStatus }}</span>
                                <div class="muted small">{{ $speaker->pivot->topic ?: $speaker->company }}</div>
                                @if ($speakerStatus !== 'declined')
                                    <div class="muted small">
                                        {{ $speaker->pivot->session_starts_at ? $speaker->pivot->session_starts_at->format('M j, g:i A').'–'.$speaker->pivot->session_ends_at?->format('g:i A') : 'Session time not set' }}@if ($speaker->pivot->room) · {{ $speaker->pivot->room }}@endif
                                        @if ($speaker->pivot->materials_due_at) · Materials due {{ $speaker->pivot->materials_due_at->format('M j') }}@endif
                                    </div>
                                @endif
                                @if ($speakerStatus === 'declined' && $speaker->pivot->response_note)
                                    <div class="muted small">“{{ $speaker->pivot->response_note }}”</div>
                                @endif
                                @if ($speakerStatus !== 'declined' && ! $event->isReadOnly())
                                    @php $sessionErrors = $errors->getBag('session'.$speaker->id); $p = $speaker->pivot; @endphp
                                    <details class="session-edit" @if ($sessionErrors->any()) open @endif>
                                        <summary class="link-button">Session details</summary>
                                        <form method="POST" action="{{ route('manage.events.speakers.update', [$event, $speaker]) }}" class="session-edit-form">
                                            @csrf
                                            @method('PUT')
                                            <div class="field">
                                                <label for="s{{ $speaker->id }}-topic">Session title</label>
                                                <input id="s{{ $speaker->id }}-topic" name="topic" maxlength="160" value="{{ old('topic', $p->topic) }}">
                                            </div>
                                            <div class="session-edit-row">
                                                <div class="field">
                                                    <label for="s{{ $speaker->id }}-start">Starts</label>
                                                    <input id="s{{ $speaker->id }}-start" type="datetime-local" name="session_starts_at" value="{{ old('session_starts_at', $p->session_starts_at?->format('Y-m-d\TH:i')) }}" min="{{ $event->starts_at->format('Y-m-d\TH:i') }}" max="{{ $event->ends_at->format('Y-m-d\TH:i') }}">
                                                </div>
                                                <div class="field">
                                                    <label for="s{{ $speaker->id }}-end">Ends</label>
                                                    <input id="s{{ $speaker->id }}-end" type="datetime-local" name="session_ends_at" value="{{ old('session_ends_at', $p->session_ends_at?->format('Y-m-d\TH:i')) }}" min="{{ $event->starts_at->format('Y-m-d\TH:i') }}" max="{{ $event->ends_at->format('Y-m-d\TH:i') }}">
                                                </div>
                                            </div>
                                            <div class="session-edit-row">
                                                <div class="field">
                                                    <label for="s{{ $speaker->id }}-room">Room</label>
                                                    <input id="s{{ $speaker->id }}-room" name="room" maxlength="120" value="{{ old('room', $p->room) }}" placeholder="e.g. Main Hall">
                                                </div>
                                                <div class="field">
                                                    <label for="s{{ $speaker->id }}-due">Materials due</label>
                                                    <input id="s{{ $speaker->id }}-due" type="datetime-local" name="materials_due_at" value="{{ old('materials_due_at', $p->materials_due_at?->format('Y-m-d\TH:i')) }}" max="{{ $event->ends_at->format('Y-m-d\TH:i') }}">
                                                </div>
                                            </div>
                                            <div class="field">
                                                <label for="s{{ $speaker->id }}-notes">Instructions for the speaker</label>
                                                <textarea id="s{{ $speaker->id }}-notes" name="instructions" rows="3" maxlength="2000" placeholder="Arrival time, AV setup, format, what to send">{{ old('instructions', $p->instructions) }}</textarea>
                                            </div>
                                            @foreach ($sessionErrors->all() as $message)
                                                <div class="error">{{ $message }}</div>
                                            @endforeach
                                            <button class="btn btn-sm btn-primary" type="submit">Save session</button>
                                        </form>
                                    </details>
                                @endif
                            </div>
                            @unless ($event->isReadOnly())
                            <form class="inline" method="POST" action="{{ route('manage.events.speakers.destroy', [$event, $speaker]) }}"
                                  data-confirm="{{ $speakerStatus === 'invited' ? 'Withdraw the invitation to '.$speaker->name.'?' : 'Remove '.$speaker->name.' from this event?' }}" data-confirm-action="{{ $speakerStatus === 'invited' ? 'Withdraw invitation' : 'Remove speaker' }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-danger" type="submit" aria-label="{{ $speakerStatus === 'invited' ? 'Withdraw invitation to' : 'Remove' }} {{ $speaker->name }}">@include('partials.icon', ['name' => 'close']){{ $speakerStatus === 'invited' ? 'Withdraw' : 'Remove' }}</button>
                            </form>
                            @endunless
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($speakerOptions->isNotEmpty() && ! $event->isReadOnly() && ! $event->speakerReplyBlocker())
                <form method="POST" action="{{ route('manage.events.speakers.store', $event) }}" style="margin-top:16px">
                    @csrf
                    <div class="field">
                        <label for="user_id">Invite a speaker</label>
                        <select id="user_id" name="user_id" required>
                            @foreach ($speakerOptions as $option)
                                <option value="{{ $option->id }}">{{ $option->name }} ({{ $option->company }})</option>
                            @endforeach
                        </select>
                        @error('user_id') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="topic">Topic (optional)</label>
                        <input id="topic" name="topic" maxlength="160">
                    </div>
                    <button class="btn btn-sm btn-primary" type="submit">@include('partials.icon', ['name' => 'mic'])Send invitation</button>
                </form>
            @endif
        </div>

        <div class="card">
            <h2>Materials</h2>
            <p class="muted small">Attendees with a confirmed registration can download approved files. Speakers' uploads wait here for your review.</p>
            @php $reviewErrors = $errors->getBag('review'); @endphp
            @if ($materials->isNotEmpty())
                <ul class="plain material-list">
                    @foreach ($materials as $material)
                        <li>
                            <div>
                                <a data-download href="{{ route('materials.download', $material) }}"><strong>{{ $material->title }}</strong></a>
                                <span class="badge badge-material-{{ $material->status }}">{{ $material->statusLabel() }}</span>
                                <div class="muted small">{{ $material->original_name }} · {{ $material->sizeLabel() }} · {{ $material->uploader->name }} · {{ $material->updated_at->format('M j, g:i A') }}</div>
                                @if ($material->status === 'rejected' && $material->review_note)
                                    <div class="muted small">Changes requested: {{ $material->review_note }}</div>
                                @endif
                            </div>
                            @unless ($event->isReadOnly())
                            <div class="row-actions">
                            @if ($material->isPending())
                                <form method="POST" action="{{ route('manage.materials.review', $material) }}">
                                    @csrf
                                    <input type="hidden" name="decision" value="approve">
                                    <button class="btn btn-sm btn-primary" type="submit" aria-label="Approve {{ $material->title }}">@include('partials.icon', ['name' => 'check'])Approve</button>
                                </form>
                                <details class="row-reject" @if ($reviewErrors->any() && old('material_id') == $material->id) open @endif>
                                    <summary class="btn btn-ghost btn-sm">Request changes</summary>
                                    <form method="POST" action="{{ route('manage.materials.review', $material) }}" class="row-reject-form">
                                        @csrf
                                        <input type="hidden" name="decision" value="reject">
                                        <input type="hidden" name="material_id" value="{{ $material->id }}">
                                        <label for="review-{{ $material->id }}">What should the speaker change?</label>
                                        <textarea id="review-{{ $material->id }}" name="review_note" rows="2" maxlength="500" required></textarea>
                                        @if (old('material_id') == $material->id)
                                            @error('review_note', 'review')<div class="error">{{ $message }}</div>@enderror
                                        @endif
                                        <button class="btn btn-danger btn-sm" type="submit">Send back</button>
                                    </form>
                                </details>
                            @endif
                            <form class="inline" method="POST" action="{{ route('materials.destroy', $material) }}" data-confirm="Remove this file? Attendees will no longer be able to download it." data-confirm-action="Remove file">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-danger" type="submit" aria-label="Remove {{ $material->title }}">@include('partials.icon', ['name' => 'trash'])Remove</button>
                            </form>
                            </div>
                            @endunless
                        </li>
                    @endforeach
                </ul>
            @endif

            @unless ($event->isReadOnly())
            <form method="POST" action="{{ route('materials.store', $event) }}" enctype="multipart/form-data" style="margin-top:16px">
                @csrf
                <div class="field">
                    <label for="material_title">Title</label>
                    <input id="material_title" name="title" value="{{ old('title') }}" required maxlength="160">
                    @error('title', 'material') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="file">File</label>
                    <input id="file" type="file" name="file" required>
                    <div class="hint">PDF, Office files, images or ZIP, up to 20 MB.</div>
                    @error('file', 'material') <div class="error">{{ $message }}</div> @enderror
                </div>
                <button class="btn btn-sm btn-primary" type="submit">@include('partials.icon', ['name' => 'upload'])Upload</button>
            </form>
            @endunless
        </div>
        <div class="card">
            <h2>Gate staff</h2>
            <p class="muted small">Only the staff listed here can scan tickets and see the live entry count for this event.</p>
            @if ($event->staff->isEmpty())
                <p class="muted">Nobody is assigned yet, so nobody can check people in.</p>
            @else
                <ul class="plain">
                    @foreach ($event->staff as $member)
                        <li>
                            <div>
                                <strong>{{ $member->name }}</strong>
                                <div class="muted small">{{ $member->email }}</div>
                            </div>
                            @unless ($event->isReadOnly())
                            <form class="inline" method="POST" action="{{ route('manage.events.staff.destroy', [$event, $member]) }}" data-confirm="Remove {{ $member->name }} from this event? They will no longer be able to scan tickets for it." data-confirm-action="Remove staff">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-danger" type="submit" aria-label="Remove {{ $member->name }}">@include('partials.icon', ['name' => 'close'])Remove</button>
                            </form>
                            @endunless
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($staffOptions->isNotEmpty() && ! $event->isReadOnly())
                <form method="POST" action="{{ route('manage.events.staff.store', $event) }}" style="margin-top:16px">
                    @csrf
                    <div class="field">
                        <label for="staff_id">Assign gate staff</label>
                        <select id="staff_id" name="staff_id" required>
                            @foreach ($staffOptions as $option)
                                <option value="{{ $option->id }}">{{ $option->name }}</option>
                            @endforeach
                        </select>
                        @error('staff_id') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <button class="btn btn-sm btn-primary" type="submit">@include('partials.icon', ['name' => 'scan'])Assign staff</button>
                </form>
            @elseif ($staffOptions->isEmpty() && $event->staff->isEmpty())
                <p class="muted small">This chapter has no active gate staff accounts. An administrator can create one under Users.</p>
            @endif
        </div>
    </div>

    @php
        $pendingProposals = $proposals->where('status', 'pending')->count();
        $callOpen = $event->speaker_proposals_open;
        $callBlocker = $event->speakerProposalBlocker();
    @endphp
    <section class="card proposals-card" id="speaker-proposals" aria-labelledby="speaker-proposals-title">
        <div class="proposals-head">
            <div>
                <h2 id="speaker-proposals-title">Speaker proposals @if ($pendingProposals)<span class="badge badge-proposal-pending">{{ $pendingProposals }} to review</span>@endif</h2>
                <p class="muted small">
                    @if ($callOpen && ! $callBlocker)
                        Call for speakers is open{{ $event->speaker_proposals_close_at ? ' until '.$event->speaker_proposals_close_at->format('M j, Y g:i A') : ' until the event starts' }}. Guest speakers apply from the event page.
                    @elseif ($callOpen)
                        Call for speakers is switched on, but not taking proposals: {{ lcfirst(rtrim($callBlocker, '.')) }}.
                    @else
                        Call for speakers is closed. Open it to let guest speakers propose a session for this event.
                    @endif
                </p>
            </div>
            @unless ($event->isReadOnly() || $event->starts_at->isPast())
                @if ($callOpen)
                    <form method="POST" action="{{ route('manage.events.speaker-call', $event) }}" data-confirm="Close the call for speakers? Proposals already sent can still be decided." data-confirm-action="Close call">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="open" value="0">
                        <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'lock'])Close call for speakers</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('manage.events.speaker-call', $event) }}" class="proposals-open">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="open" value="1">
                        <div class="field">
                            <label for="close_at">Closes (optional)</label>
                            <input id="close_at" name="close_at" type="datetime-local" value="{{ old('close_at') }}" max="{{ $event->starts_at->format('Y-m-d\TH:i') }}" aria-describedby="close-at-help @error('close_at') close-at-error @enderror">
                            <span class="muted small" id="close-at-help">Leave empty to take proposals until the event starts.</span>
                            @error('close_at')<div class="error" id="close-at-error">{{ $message }}</div>@enderror
                        </div>
                        <button class="btn btn-sm btn-primary" type="submit">@include('partials.icon', ['name' => 'mic'])Open call for speakers</button>
                    </form>
                @endif
            @endunless
        </div>

        @if ($proposals->isEmpty())
            <p class="muted">No proposals yet.</p>
        @else
            @php $decisionErrors = $errors->getBag('decision'); @endphp
            <ul class="proposal-list">
                @foreach ($proposals as $proposal)
                    <li class="proposal-item">
                        <div class="proposal-main">
                            <p class="proposal-title"><strong>{{ $proposal->topic }}</strong> <span class="badge badge-proposal-{{ $proposal->status }}">{{ $proposal->statusLabel() }}</span></p>
                            <p class="small">{{ $proposal->speaker->name }}@if ($proposal->speaker->company) · {{ $proposal->speaker->company }}@endif · <span class="muted" title="{{ $proposal->created_at->format('M j, Y g:i A') }}">sent {{ $proposal->created_at->diffForHumans() }}</span></p>
                            <p class="proposal-summary">{{ $proposal->summary }}</p>
                            @if ($proposal->experience)
                                <p class="small"><span class="muted">Experience:</span> {{ $proposal->experience }}</p>
                            @endif
                            @if ($proposal->link)
                                <p class="small"><a href="{{ $proposal->link }}" target="_blank" rel="noopener noreferrer nofollow">{{ Str::limit($proposal->link, 60) }}</a></p>
                            @endif
                            @unless ($proposal->isPending())
                                <p class="small muted">{{ $proposal->statusLabel() }} by {{ $proposal->decider?->name ?? 'a former organiser' }} {{ $proposal->decided_at?->diffForHumans() }}@if ($proposal->decision_note): “{{ $proposal->decision_note }}”@endif</p>
                            @endunless
                        </div>
                        @if ($proposal->isPending() && ! $event->isReadOnly())
                            <div class="row-actions">
                                <form method="POST" action="{{ route('manage.events.proposals.decide', [$event, $proposal]) }}"
                                      data-confirm="Accept “{{ $proposal->topic }}” from {{ $proposal->speaker->name }}? They join the programme straight away." data-confirm-action="Accept proposal">
                                    @csrf
                                    <input type="hidden" name="decision" value="accept">
                                    <button class="btn btn-primary btn-sm" type="submit">@include('partials.icon', ['name' => 'check'])Accept</button>
                                </form>
                                <details class="row-reject" @if ($decisionErrors->has('decision_note') && old('proposal_id') == $proposal->id) open @endif>
                                    <summary class="btn btn-ghost btn-sm">Decline</summary>
                                    <form method="POST" action="{{ route('manage.events.proposals.decide', [$event, $proposal]) }}" class="row-reject-form">
                                        @csrf
                                        <input type="hidden" name="decision" value="decline">
                                        <input type="hidden" name="proposal_id" value="{{ $proposal->id }}">
                                        <label for="decline-proposal-{{ $proposal->id }}">Reason (the speaker sees this)</label>
                                        <textarea id="decline-proposal-{{ $proposal->id }}" name="decision_note" rows="2" maxlength="500" required></textarea>
                                        @if (old('proposal_id') == $proposal->id)
                                            @error('decision_note', 'decision')<div class="error">{{ $message }}</div>@enderror
                                        @endif
                                        <button class="btn btn-danger btn-sm" type="submit">Decline proposal</button>
                                    </form>
                                </details>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <div class="page-head" style="margin-bottom:10px">
        <h2>{{ request()->boolean('attendance') ? 'Attendance record' : 'Registrations' }}</h2>
        <div class="actions">
            @if (request()->boolean('attendance'))
                <a class="btn btn-sm" href="{{ route('manage.events.show', $event) }}">All registrations</a>
            @else
                <a class="btn btn-sm" href="{{ route('manage.events.show', [$event, 'attendance' => 1]) }}">Checked in only</a>
            @endif
            <a class="btn btn-sm" data-download href="{{ route('manage.events.export', $event) }}">Export CSV</a>
        </div>
    </div>
    @inject('checkIns', 'App\Services\CheckInService')
    @php($canCorrectAttendance = Gate::allows('correct-attendance', $event) && $event->starts_at->isPast() && $event->status !== 'cancelled' && ! $event->isReadOnly())
    @if ($registrations->isEmpty())
        <div class="empty">{{ request()->boolean('attendance') ? 'Nobody has checked in yet.' : 'Nobody has registered yet.' }}</div>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Reference</th><th>Attendee</th><th>Company</th><th>Status</th><th>Registered</th><th>Checked in</th><th class="num">Paid</th>@if ($canCorrectAttendance)<th><span class="sr-only">Attendance</span></th>@endif</tr>
                </thead>
                <tbody>
                    @foreach ($registrations as $registration)
                        <tr>
                            <td class="mono">{{ $registration->reference_code }}</td>
                            <td>
                                {{ $registration->user->name }}
                                <div class="muted small">{{ $registration->user->email }}</div>
                            </td>
                            <td>{{ $registration->user->company }}</td>
                            <td><span class="badge badge-{{ $registration->status }}">{{ ucfirst($registration->status) }}</span></td>
                            <td class="nowrap">{{ $registration->created_at->format('M j, Y') }}</td>
                            <td class="nowrap">
                                {{ $registration->checked_in_at?->format('M j, g:i A') ?? '-' }}
                                @if ($registration->corrections->isNotEmpty())
                                    <details class="correction-history">
                                        <summary>Corrected by hand</summary>
                                        <ol>
                                            @foreach ($registration->corrections as $correction)
                                                <li>
                                                    <strong>{{ implode('; ', $correction->changes()) }}</strong>
                                                    <div class="muted">{{ $correction->reason }}</div>
                                                    <div class="muted">{{ $correction->corrector?->name ?? 'Former user' }} · {{ $correction->created_at->format('M j, Y g:i A') }}</div>
                                                </li>
                                            @endforeach
                                        </ol>
                                    </details>
                                @endif
                            </td>
                            <td class="num">${{ number_format((float) $registration->amount_paid, 2) }}</td>
                            @if ($canCorrectAttendance)
                                <td class="right">
                                    @if (! $checkIns->attendanceCorrectionBlocker($registration))
                                        <details class="row-reject">
                                            <summary class="btn btn-sm">{{ $registration->checked_in_at ? 'Remove admission…' : 'Mark attended…' }}</summary>
                                            <form method="POST" action="{{ route('manage.events.attendance.correct', [$event, $registration]) }}" class="row-reject-form"
                                                  data-confirm="{{ $registration->checked_in_at ? 'Remove '.$registration->user->name.'\'s admission? The gate scan stays on record.' : 'Record '.$registration->user->name.' as attended?' }}"
                                                  data-confirm-action="{{ $registration->checked_in_at ? 'Remove admission' : 'Mark attended' }}">
                                                @csrf
                                                <input type="hidden" name="attended" value="{{ $registration->checked_in_at ? 0 : 1 }}">
                                                @unless ($registration->checked_in_at)
                                                    <label for="attended-at-{{ $registration->id }}">Arrived at</label>
                                                    <input id="attended-at-{{ $registration->id }}" type="datetime-local" name="attended_at" required
                                                           min="{{ $event->starts_at->format('Y-m-d\TH:i') }}" max="{{ $event->ends_at->min(now())->format('Y-m-d\TH:i') }}"
                                                           value="{{ $event->starts_at->format('Y-m-d\TH:i') }}">
                                                @endunless
                                                <label for="attendance-reason-{{ $registration->id }}">Reason (kept with the record)</label>
                                                <textarea id="attendance-reason-{{ $registration->id }}" name="reason" rows="2" minlength="5" maxlength="500" required></textarea>
                                                <button class="btn btn-primary btn-sm" type="submit">{{ $registration->checked_in_at ? 'Remove admission' : 'Mark attended' }}</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $registrations->links() }}
    @endif

    @include('manage.events.history')
@endsection
