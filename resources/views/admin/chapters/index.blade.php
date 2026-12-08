@extends('layouts.app')

@section('title', 'Chapters')
@section('noindex', '1')

@use('App\Models\Chapter')

@php
    $total = $statusCounts->sum();
    $cards = [
        ['label' => 'All chapters', 'status' => null, 'icon' => 'globe', 'tone' => 'gold', 'value' => $total, 'detail' => 'Every chapter, archived ones included'],
        ['label' => 'Active', 'status' => Chapter::ACTIVE, 'icon' => 'check', 'tone' => 'green', 'value' => $statusCounts[Chapter::ACTIVE] ?? 0, 'detail' => 'Running events and taking on work'],
        ['label' => 'Inactive', 'status' => Chapter::INACTIVE, 'icon' => 'lock', 'tone' => 'amber', 'value' => $statusCounts[Chapter::INACTIVE] ?? 0, 'detail' => 'Keep their events, take on nothing new'],
        ['label' => 'Archived', 'status' => Chapter::ARCHIVED, 'icon' => 'file', 'tone' => 'gold', 'value' => $statusCounts[Chapter::ARCHIVED] ?? 0, 'detail' => 'Read-only history'],
    ];
@endphp

@section('content')
    <div class="page-head">
        <div>
            <div class="eyebrow">Administration</div>
            <h1>Regional chapters</h1>
            <p class="muted">Chapters with history are never deleted: deactivate one to pause new work, or archive it to keep it read-only.</p>
        </div>
        <a class="btn btn-primary has-fab" href="{{ route('admin.chapters.create') }}">@include('partials.icon', ['name' => 'plus'])New chapter</a>
    </div>
    @include('partials.fab', ['href' => route('admin.chapters.create'), 'label' => 'New chapter'])

    <nav class="al-stats" aria-label="Chapters by status">
        @foreach ($cards as $card)
            @php $active = request('status') === $card['status'] || ($card['status'] === null && ! request('status')); @endphp
            <a @class(['al-stat', 'al-stat-'.$card['tone'], 'is-active' => $active]) href="{{ route('admin.chapters.index', array_filter(['status' => $card['status'], 'q' => request('q'), 'region' => request('region')])) }}" @if ($active) aria-current="true" @endif>
                <span class="al-stat-icon">@include('partials.icon', ['name' => $card['icon']])</span>
                <span class="al-stat-text">
                    <span class="al-stat-label">{{ $card['label'] }}</span>
                    <strong>{{ number_format($card['value']) }}</strong>
                    <span class="al-stat-detail">{{ $card['detail'] }}</span>
                </span>
            </a>
        @endforeach
    </nav>

    <form class="toolbar" method="GET" data-clean-query action="{{ route('admin.chapters.index') }}" role="search" aria-label="Search and filter chapters">
        <div class="toolbar-search">
            @include('partials.icon', ['name' => 'search'])
            <input type="search" name="q" value="{{ request('q') }}" maxlength="100" placeholder="Search name, code or region" aria-label="Search chapters">
        </div>
        @component('partials.filter-more', ['active' => count(array_filter(request()->only(['region', 'status']))), 'inline' => true])
            <select name="region" aria-label="Region">
                <option value="">All regions</option>
                @foreach ($regions as $region)
                    <option value="{{ $region }}" @selected(request('region') === $region)>{{ $region }}</option>
                @endforeach
            </select>
            <select name="status" aria-label="Status">
                <option value="">Any status</option>
                @foreach (Chapter::STATUSES as $value => $label)
                    <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="toolbar-actions">
                <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'filter'])Filter</button>
                @if ($filtered)
                    <a class="btn btn-ghost btn-sm" href="{{ route('admin.chapters.index') }}">Clear</a>
                @endif
            </div>
        @endcomponent
    </form>

    @if ($rows->isEmpty())
        <div class="empty">{{ $filtered ? 'No chapters match these filters.' : 'No chapters yet.' }}</div>
    @else
        <div class="table-wrap">
            <table class="table chapters-table">
                <thead>
                    <tr>
                        <th>Chapter</th><th>Status</th><th>Managers</th>
                        <th class="num">Events</th><th class="num">Tickets</th><th class="num">Revenue</th><th class="num" title="Checked in, of tickets for events that have started">Attended</th>
                        <th>Created</th><th><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr @class(['is-deactivated' => $row['status'] !== Chapter::ACTIVE])>
                            <td>
                                <a class="table-link" href="{{ route('admin.chapters.show', $row['id']) }}"><strong>{{ $row['name'] }}</strong></a>
                                <div class="muted small"><span class="mono">{{ $row['code'] }}</span> · {{ $row['region'] }}</div>
                            </td>
                            <td><span class="badge badge-chapter-{{ $row['status'] }}">{{ Chapter::STATUSES[$row['status']] ?? $row['status'] }}</span></td>
                            <td class="small">
                                @forelse ($row['managers'] as $manager)
                                    <div>{{ $manager }}</div>
                                @empty
                                    <span class="muted">None assigned</span>
                                @endforelse
                            </td>
                            <td class="num">{{ number_format($row['events']) }}</td>
                            <td class="num">{{ number_format($row['tickets']) }}</td>
                            <td class="num">${{ number_format($row['revenue'], 2) }}</td>
                            <td class="num" title="Checked in, of tickets for events that have started">{{ $row['tickets_started'] > 0 ? $row['attendance_rate'].'%' : '-' }}</td>
                            <td class="nowrap small">{{ $row['created_at']?->format('M j, Y') ?? '-' }}</td>
                            <td class="right nowrap">
                                <div class="row-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.chapters.show', $row['id']) }}" aria-label="View {{ $row['name'] }}">@include('partials.icon', ['name' => 'eye'])View</a>
                                    <a class="btn btn-ghost btn-sm btn-icon" href="{{ route('manage.dashboard', ['chapter' => $row['id']]) }}" aria-label="Performance of {{ $row['name'] }}" data-tip="Performance">@include('partials.icon', ['name' => 'chart'])</a>
                                    <a class="btn btn-ghost btn-sm btn-icon" href="{{ route('admin.matrix', ['chapter' => $row['id']]) }}" aria-label="Participation in {{ $row['name'] }}" data-tip="Participation">@include('partials.icon', ['name' => 'users'])</a>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
