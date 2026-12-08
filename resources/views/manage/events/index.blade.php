@extends('layouts.app')

@section('title', 'Manage events')
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">{{ auth()->user()->isAdmin() ? 'All chapters' : auth()->user()->chapter?->name }}</div>
            <h1>Manage events</h1>
        </div>
        <a class="btn btn-primary has-fab" href="{{ route('manage.events.create') }}">@include('partials.icon', ['name' => 'plus'])New event</a>
    </div>
    @include('partials.fab', ['href' => route('manage.events.create'), 'label' => 'New event'])

    <form class="toolbar" method="GET" data-clean-query action="{{ route('manage.events.index') }}" aria-label="Search and filter events">
        <div class="toolbar-search">
            @include('partials.icon', ['name' => 'search'])
            <input type="search" name="q" value="{{ request('q') }}" placeholder="Search by title" aria-label="Search events">
        </div>
        @component('partials.filter-more', ['active' => count(array_filter(request()->only(['phase']))), 'inline' => true])
            <select name="phase" aria-label="Lifecycle stage">
                <option value="">Active events</option>
                @foreach (\App\Models\Event::PHASES as $value => $label)
                    <option value="{{ $value }}" @selected(request('phase') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="toolbar-actions">
                <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'filter'])Filter</button>
                @if (request()->hasAny(['q', 'phase']))
                    <a class="btn btn-ghost btn-sm" href="{{ route('manage.events.index') }}">Clear</a>
                @endif
            </div>
        @endcomponent
    </form>

    @if ($events->isEmpty())
        <div class="empty">No events found.</div>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Starts</th>
                        <th>Published</th>
                        <th>Stage</th>
                        <th class="num">Tickets</th>
                        <th class="num">Revenue</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($events as $event)
                        <tr>
                            <td>
                                <a href="{{ route('manage.events.show', $event) }}"><strong>{{ $event->title }}</strong></a>
                                <div class="muted small">
                                    {{ $event->chapter->code }} · {{ $event->typeLabel() }}
                                    @if ($event->parent) · inside {{ $event->parent->title }} @endif
                                </div>
                            </td>
                            <td class="nowrap">{{ $event->starts_at->format('M j, Y') }}</td>
                            <td><span class="badge badge-pub-{{ $event->publicationStatus() }}">{{ $event->publicationLabel() }}</span></td>
                            <td>
                                <span class="badge badge-phase-{{ $event->phase() }}">{{ $event->phaseLabel() }}</span>
                                @if (in_array($event->phase(), \App\Models\Event::PRE_EVENT_PHASES, true))
                                    <div class="muted small">{{ $event->registration_opens_at->format('M j') }} – {{ $event->registration_closes_at->format('M j') }}</div>
                                @endif
                            </td>
                            <td class="num">{{ number_format($event->confirmed_registrations_count) }} / {{ number_format($event->capacity) }}</td>
                            <td class="num">${{ number_format((float) $event->revenue, 2) }}</td>
                            <td class="right nowrap"><a class="btn btn-sm" href="{{ route('manage.events.show', $event) }}" aria-label="Manage {{ $event->title }}">Manage @include('partials.icon', ['name' => 'arrow'])</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $events->links() }}
    @endif
@endsection
