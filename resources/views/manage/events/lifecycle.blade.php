{{--
    The event's lifecycle on its management page: where it is, what must be done before publishing, and the actions
    allowed now. Actions that do not apply at this stage are left out; blocked ones are shown disabled with the reason.
    Expects: $event, $actions and $checklist (from EventLifecycle).
--}}
@php
    $phase = $event->phase();
    $steps = [
        'draft' => 'Draft',
        'opens_soon' => 'Published',
        'registration_open' => 'Registration open',
        'registration_closed' => 'Registration closed',
        'ongoing' => 'Ongoing',
        'completed' => 'Completed',
        'archived' => 'Archived',
    ];
    $stepKeys = array_keys($steps);
    $position = array_search($phase === 'unpublished' ? 'draft' : $phase, $stepKeys, true);
    $tickets = $event->confirmedCount();
    $describe = [
        'publish' => 'Make the event visible to attendees. Registration opens '.($event->registration_opens_at->isFuture() ? 'on '.$event->registration_opens_at->format('M j, Y g:i A') : 'straight away').'.',
        'close_registration' => 'Stop new registrations now, before the '.$event->registration_closes_at->format('M j').' cutoff. Tickets already issued stay valid.',
        'reopen_registration' => 'Accept registrations again until '.$event->registration_closes_at->format('M j, Y g:i A').'.',
        'archive' => 'Make the event read-only and take it off the working list. Reports and attendance records keep it.',
        'unpublish' => 'Hide the event from attendees and stop new registrations. The '.$tickets.' tickets already issued stay valid.',
        'cancel' => 'Call the event off. Ticket holders, speakers and gate staff are emailed your reason; every record is kept.',
        'delete' => 'Remove a draft created by mistake. Only possible while nothing is attached to it.',
    ];
    $confirm = [
        'publish' => ['Publish "'.$event->title.'"? Attendees will be able to see it.', 'Publish'],
        'close_registration' => ['Close registration now? The '.$tickets.' people already registered keep their tickets.', 'Close registration'],
        'reopen_registration' => ['Reopen registration until '.$event->registration_closes_at->format('M j, Y g:i A').'?', 'Reopen registration'],
        'archive' => ['Archive "'.$event->title.'"? It becomes read-only and leaves the working list.', 'Archive'],
        'unpublish' => ['Unpublish "'.$event->title.'"? It disappears from the event list and new registrations stop. The '.$tickets.' existing tickets are kept.', 'Unpublish'],
        'cancel' => ['Cancel "'.$event->title.'"? Everyone affected is emailed now. This cannot be undone.', 'Cancel event'],
        'delete' => ['Delete "'.$event->title.'" permanently? This cannot be undone.', 'Delete permanently'],
    ];
    $style = [
        'publish' => 'btn-primary', 'close_registration' => '', 'reopen_registration' => 'btn-success', 'archive' => '',
        'unpublish' => '', 'cancel' => 'btn-danger', 'delete' => 'btn-danger',
    ];
    $icons = [
        'publish' => 'eye', 'close_registration' => 'lock', 'reopen_registration' => 'refresh', 'archive' => 'file',
        'unpublish' => 'close', 'cancel' => 'alert', 'delete' => 'trash',
    ];
    $main = collect($actions)->only(['publish', 'close_registration', 'reopen_registration', 'archive'])->where('visible', true);
    $danger = collect($actions)->only(['unpublish', 'cancel', 'delete'])->where('visible', true);
@endphp

<section class="lc-grid" aria-label="Lifecycle">
    <div class="card lc-card">
        <header class="ua-card-head">
            <h2>@include('partials.icon', ['name' => 'calendar'])Lifecycle</h2>
            <span class="badge badge-phase-{{ $phase }}">{{ $event->phaseLabel() }}</span>
        </header>

        @if ($phase === 'cancelled')
            <div class="notice notice-danger" role="note">
                @include('partials.icon', ['name' => 'alert'])
                <div>
                    <strong>Cancelled {{ $event->cancelled_at?->format('M j, Y g:i A') }}@if ($event->canceller) by {{ $event->canceller->name }}@endif</strong>
                    <div class="small">{{ $event->cancellation_reason }}</div>
                </div>
            </div>
        @elseif ($phase === 'unpublished')
            <div class="notice notice-info" role="note">
                @include('partials.icon', ['name' => 'eye'])
                <div>
                    <strong>Hidden from attendees.</strong>
                    <div class="small">New registrations are stopped. The {{ $tickets }} tickets already issued stay valid.</div>
                </div>
            </div>
        @endif

        <ol class="lc-steps" @if ($phase === 'cancelled') data-cancelled @endif>
            @foreach ($steps as $key => $label)
                @php $index = $loop->index; @endphp
                <li @class([
                    'is-done' => $position !== false && $index < $position,
                    'is-current' => $index === $position,
                ]) @if ($index === $position) aria-current="step" @endif>
                    <span class="lc-dot" aria-hidden="true"></span>
                    <span class="lc-step-label">{{ $label }}</span>
                </li>
            @endforeach
        </ol>

        <dl class="lc-facts">
            <div><dt>Registration opens</dt><dd>{{ $event->registration_opens_at->format('M j, Y g:i A') }}</dd></div>
            <div><dt>Registration cutoff</dt><dd>{{ $event->registration_closes_at->format('M j, Y g:i A') }}@if ($event->registration_closed_at)<span class="muted small"> · closed early {{ $event->registration_closed_at->format('M j') }}</span>@endif</dd></div>
            <div><dt>Event</dt><dd>{{ $event->dateRange() }}</dd></div>
            <div><dt>Tickets</dt><dd>{{ number_format($tickets) }} of {{ number_format($event->capacity) }}</dd></div>
        </dl>

        @if ($checklist)
            <h3 class="lc-subhead">Before publishing</h3>
            <ul class="lc-checklist">
                @foreach ($checklist as $item)
                    <li @class(['is-ok' => $item['ok']])>
                        @include('partials.icon', ['name' => $item['ok'] ? 'check' : 'close'])
                        <div>
                            {{ $item['label'] }}
                            <span class="sr-only">{{ $item['ok'] ? '(done)' : '(missing)' }}</span>
                            @if ($item['detail'])
                                <div class="muted small">{{ $item['detail'] }}</div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="card lc-card">
        <header class="ua-card-head">
            <h2>@include('partials.icon', ['name' => 'shield'])Actions</h2>
        </header>

        @if ($main->isEmpty() && $danger->isEmpty())
            <p class="muted small">Nothing to do at this stage. The event's records stay available below and in reports.</p>
        @endif

        @foreach ($main as $action => $info)
            <div class="lc-action">
                <div class="lc-action-text">
                    <strong>{{ $info['label'] }}</strong>
                    <p class="muted small">{{ $describe[$action] }}</p>
                    @unless ($info['allowed'])
                        <p class="lc-why" id="why-{{ $action }}">@include('partials.icon', ['name' => 'lock']){{ $info['reason'] }}</p>
                    @endunless
                </div>
                @if ($info['allowed'])
                    <form method="POST" action="{{ route('manage.events.lifecycle', [$event, $action]) }}" data-confirm="{{ $confirm[$action][0] }}" data-confirm-action="{{ $confirm[$action][1] }}">
                        @csrf
                        <button class="btn btn-sm {{ $style[$action] }}" type="submit">@include('partials.icon', ['name' => $icons[$action]]){{ $info['label'] }}</button>
                    </form>
                @else
                    <button class="btn btn-sm {{ $style[$action] }}" type="button" disabled aria-describedby="why-{{ $action }}">@include('partials.icon', ['name' => $icons[$action]]){{ $info['label'] }}</button>
                @endif
            </div>
        @endforeach

        @if ($danger->isNotEmpty())
            <div class="lc-danger" role="group" aria-labelledby="lc-danger-title">
                <h3 class="lc-subhead" id="lc-danger-title">Danger zone</h3>
                @foreach ($danger as $action => $info)
                    <div class="lc-action">
                        <div class="lc-action-text">
                            <strong>{{ $info['label'] }}</strong>
                            <p class="muted small">{{ $describe[$action] }}</p>
                            @unless ($info['allowed'])
                                <p class="lc-why" id="why-{{ $action }}">@include('partials.icon', ['name' => 'lock']){{ $info['reason'] }}</p>
                            @endunless
                        </div>
                        @if (! $info['allowed'])
                            <button class="btn btn-sm {{ $style[$action] }}" type="button" disabled aria-describedby="why-{{ $action }}">@include('partials.icon', ['name' => $icons[$action]]){{ $info['label'] }}</button>
                        @elseif ($action === 'cancel')
                            <details class="lc-cancel" @if ($errors->has('cancellation_reason')) open @endif>
                                <summary class="btn btn-sm btn-danger">@include('partials.icon', ['name' => $icons[$action]]){{ $info['label'] }}…</summary>
                                <form method="POST" action="{{ route('manage.events.lifecycle', [$event, 'cancel']) }}" data-confirm="{{ $confirm['cancel'][0] }}" data-confirm-action="{{ $confirm['cancel'][1] }}">
                                    @csrf
                                    <div class="field">
                                        <label for="cancellation_reason">Reason for cancelling</label>
                                        <textarea id="cancellation_reason" name="cancellation_reason" required minlength="10" maxlength="1000" rows="3" placeholder="e.g. The venue is closed for repairs. Refunds will be issued within 14 days.">{{ old('cancellation_reason') }}</textarea>
                                        <div class="hint">Sent to everyone affected and kept in the audit log.</div>
                                        @error('cancellation_reason') <div class="error">{{ $message }}</div> @enderror
                                    </div>
                                    <button class="btn btn-sm btn-danger" type="submit">@include('partials.icon', ['name' => 'alert'])Cancel event and notify</button>
                                </form>
                            </details>
                        @elseif ($action === 'delete')
                            <form method="POST" action="{{ route('manage.events.destroy', $event) }}" data-confirm="{{ $confirm['delete'][0] }}" data-confirm-action="{{ $confirm['delete'][1] }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-danger" type="submit">@include('partials.icon', ['name' => 'trash']){{ $info['label'] }}</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('manage.events.lifecycle', [$event, $action]) }}" data-confirm="{{ $confirm[$action][0] }}" data-confirm-action="{{ $confirm[$action][1] }}">
                                @csrf
                                <button class="btn btn-sm {{ $style[$action] }}" type="submit">@include('partials.icon', ['name' => $icons[$action]]){{ $info['label'] }}</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</section>
