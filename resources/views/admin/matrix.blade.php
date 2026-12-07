@extends('layouts.app')

@section('title', 'Participation matrix')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">Administration</div>
            <h1>Event participation matrix</h1>
        </div>
        <form method="GET" action="{{ route('admin.matrix') }}" class="matrix-chapter">
            <label class="ss-filter-label" for="matrix-chapter">@include('partials.icon', ['name' => 'globe'])Chapter</label>
            <select id="matrix-chapter" name="chapter" data-autosubmit>
                @foreach ($chapters as $option)
                    <option value="{{ $option->id }}" @selected($chapter && $chapter->id === $option->id)>{{ $option->name }}</option>
                @endforeach
            </select>
        </form>
    </div>

    @if (! $chapter || $events->isEmpty())
        <div class="empty">This chapter has no published events yet.</div>
    @else
        {{-- One compact bar: the three counts on the left, the key on the right. --}}
        <div class="matrix-bar">
            <dl class="matrix-summary">
                <div><dt>People</dt><dd>{{ number_format($people->total()) }}</dd></div>
                <div class="is-accent"><dt>Multi-event</dt><dd>{{ number_format($multiEventCount) }}</dd></div>
                <div><dt>Events</dt><dd>{{ $events->count() }}</dd></div>
            </dl>
            <ul class="matrix-legend" aria-label="Key">
                <li><span class="mark mark-registered">@include('partials.icon', ['name' => 'ticket'])</span>Registered</li>
                <li><span class="mark mark-attended">@include('partials.icon', ['name' => 'check'])</span>Checked in</li>
                <li><span class="mark mark-none"></span>Not registered</li>
            </ul>
        </div>

        {{-- Names stay pinned on the left while the event columns scroll sideways. --}}
        <div class="table-wrap matrix-wrap">
            <table class="table matrix">
                <thead>
                    <tr>
                        <th scope="col" class="matrix-person">Attendee <span>{{ $chapter->code }} events</span></th>
                        @foreach ($events as $event)
                            <th scope="col" class="event-col">
                                <a href="{{ route('manage.events.show', $event) }}" title="{{ $event->title }} · {{ $event->starts_at->format('M j, Y') }}">
                                    <span class="event-col-date">{{ $event->starts_at->format('M j') }}</span>
                                    <span class="event-col-title">{{ $event->title }}</span>
                                </a>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($people as $person)
                        <tr>
                            <th scope="row" class="matrix-person">
                                <span class="matrix-person-text">
                                    <strong>{{ $person->name }}</strong>
                                    <span>{{ $person->company ?: '—' }}</span>
                                </span>
                                <span class="matrix-count" title="Registered for {{ $person->events_in_chapter }} {{ Str::plural('event', $person->events_in_chapter) }} in {{ $chapter->code }}">{{ $person->events_in_chapter }}</span>
                            </th>
                            @foreach ($events as $event)
                                @php
                                    $cell = $person->registrations->get($event->id);
                                @endphp
                                <td class="cell">
                                    @if ($cell && $cell->checked_in_at)
                                        <span class="mark mark-attended" title="Checked in {{ $cell->checked_in_at->format('M j, g:i A') }}">@include('partials.icon', ['name' => 'check'])<span class="sr-only">Checked in</span></span>
                                    @elseif ($cell)
                                        <span class="mark mark-registered" title="Registered, reference {{ $cell->reference_code }}">@include('partials.icon', ['name' => 'ticket'])<span class="sr-only">Registered</span></span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ $events->count() + 1 }}" class="muted">No registrations in this chapter yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $people->links() }}
    @endif
@endsection
