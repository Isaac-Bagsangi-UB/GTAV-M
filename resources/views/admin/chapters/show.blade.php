@extends('layouts.app')

@section('title', $chapter->name)
@section('noindex', '1')

@use('App\Models\Chapter')
@use('App\Models\AuditLog')

@php
    // The record summary travels into every confirmation dialog, so the numbers are in front of whoever confirms.
    $countsLine = collect([
        'Events' => $counts['events'], 'Registrations' => $counts['registrations'], 'Valid tickets' => $counts['tickets'],
        'Attendance records' => $counts['check_ins'], 'Assigned users' => $counts['users'],
        'Uploaded documents' => $counts['materials'], 'Financial records' => $counts['financial_records'],
    ])->map(fn ($value, $label) => $label.': '.number_format($value))->implode("\n");
    $confirmText = fn (string $question, array $info) => $question."\n\nChapter: ".$chapter->name."\n".$countsLine
        .($info['warnings'] ? "\n\n".implode("\n", $info['warnings']) : '');
    $describe = [
        'deactivate' => 'Pause the chapter. Its events, tickets and records stay exactly as they are, but it takes on no new events, publishing, staff or accounts.',
        'reactivate' => 'Let the chapter create and publish events and take on staff again.',
        'archive' => 'Keep the chapter as read-only history. Everything stays in reports; nothing in it can change.',
        'restore' => 'Bring an archived chapter back as inactive, so its details can be corrected or it can be reactivated.',
        'delete' => 'Remove a chapter created by mistake. Only possible while nothing at all is linked to it.',
    ];
    $icons = ['deactivate' => 'lock', 'reactivate' => 'refresh', 'archive' => 'file', 'restore' => 'back', 'delete' => 'trash'];
    $style = ['deactivate' => '', 'reactivate' => 'btn-success', 'archive' => '', 'restore' => '', 'delete' => 'btn-danger'];
    $verbs = [
        'deactivate' => ['Deactivate '.$chapter->name.'?', 'Deactivate'],
        'reactivate' => ['Reactivate '.$chapter->name.'?', 'Reactivate'],
        'archive' => ['Archive '.$chapter->name.'? It becomes read-only.', 'Archive'],
        'restore' => ['Restore '.$chapter->name.' as an inactive chapter?', 'Restore'],
        'delete' => ['Delete '.$chapter->name.' permanently? This cannot be undone.', 'Delete permanently'],
    ];
    $visible = collect($actions)->where('visible', true);
    $metrics = [
        ['label' => 'Events', 'icon' => 'calendar', 'tone' => 'gold', 'value' => number_format($row['events']), 'detail' => number_format($counts['upcoming_events']).' upcoming · '.number_format($counts['ongoing_events']).' ongoing'],
        ['label' => 'Tickets', 'icon' => 'ticket', 'tone' => 'gold', 'value' => number_format($row['tickets']), 'detail' => $row['capacity'] > 0 ? $row['fill_rate'].'% of '.number_format($row['capacity']).' seats' : 'No seats on sale'],
        ['label' => 'Revenue', 'icon' => 'coins', 'tone' => 'green', 'value' => '$'.number_format($row['revenue'], 2), 'detail' => 'Confirmed registrations only'],
        ['label' => 'Attendance', 'icon' => 'scan', 'tone' => 'amber', 'value' => $row['tickets_started'] > 0 ? $row['attendance_rate'].'%' : '-', 'detail' => number_format($row['checked_in']).' checked in of '.number_format($row['tickets_started']).' started'],
    ];
@endphp

@section('content')
    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => ['Chapters' => route('admin.chapters.index'), $chapter->name => null]])
            <h1>{{ $chapter->name }}</h1>
            <div class="chapter-head-meta">
                <span class="badge badge-chapter-{{ $chapter->status }}">{{ $chapter->statusLabel() }}</span>
                <span class="mono">{{ $chapter->code }}</span>
                <span class="muted">{{ $chapter->region }}</span>
            </div>
        </div>
        <div class="row-actions">
            <a class="btn btn-sm btn-ghost" href="{{ route('manage.dashboard', ['chapter' => $chapter->id]) }}">@include('partials.icon', ['name' => 'chart'])Performance</a>
            <a class="btn btn-sm btn-ghost" href="{{ route('admin.matrix', ['chapter' => $chapter->id]) }}">@include('partials.icon', ['name' => 'users'])Participation</a>
            @unless ($chapter->isArchived())
                <a class="btn btn-sm btn-primary" href="{{ route('admin.chapters.edit', $chapter) }}">@include('partials.icon', ['name' => 'edit'])Edit chapter</a>
            @endunless
        </div>
    </div>

    @unless ($chapter->isActive())
        <div @class(['notice', 'notice-warn' => ! $chapter->isArchived(), 'notice-info' => $chapter->isArchived()]) role="note">
            @include('partials.icon', ['name' => $chapter->isArchived() ? 'file' : 'lock'])
            <div>
                <strong>
                    {{ $chapter->isArchived() ? 'Archived' : 'Inactive' }}@if ($chapter->status_changed_at) since {{ $chapter->status_changed_at->format('M j, Y') }}@endif
                    @if ($chapter->statusChanger) by {{ $chapter->statusChanger->name }}@endif
                </strong>
                @if ($chapter->status_reason)
                    <div class="small">{{ $chapter->status_reason }}</div>
                @endif
                <div class="small muted">{{ $chapter->isArchived() ? 'Read-only. Its events, tickets, attendance and revenue stay in reports.' : 'Its events and records are unchanged. It takes on no new events, publishing, staff or accounts.' }}</div>
            </div>
        </div>
    @endunless

    @if ($errors->has('action'))
        <div class="flash flash-error" role="alert">
            <strong>That action is not possible right now.</strong>
            <ul class="chapter-blockers">
                @foreach ($errors->get('action') as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="al-stats chapter-metrics" role="group" aria-label="Performance">
        @foreach ($metrics as $metric)
            <div class="al-stat al-stat-{{ $metric['tone'] }}">
                <span class="al-stat-icon">@include('partials.icon', ['name' => $metric['icon']])</span>
                <span class="al-stat-text">
                    <span class="al-stat-label">{{ $metric['label'] }}</span>
                    <strong>{{ $metric['value'] }}</strong>
                    <span class="al-stat-detail">{{ $metric['detail'] }}</span>
                </span>
            </div>
        @endforeach
    </div>

    <section class="lc-grid" aria-label="Chapter overview">
        <div class="card lc-card">
            <header class="ua-card-head">
                <h2>@include('partials.icon', ['name' => 'layers'])Related records</h2>
                <span class="muted small">Counted just now</span>
            </header>
            <dl class="chapter-records">
                @foreach ($summary as $item)
                    <div><dt>{{ $item['label'] }}</dt><dd>{{ $item['value'] }}</dd></div>
                @endforeach
                <div><dt>Revenue (confirmed)</dt><dd>${{ number_format($counts['revenue'], 2) }}</dd></div>
            </dl>
            <dl class="lc-facts chapter-facts">
                <div><dt>Created</dt><dd>{{ $chapter->created_at?->format('M j, Y') ?? '-' }}</dd></div>
                <div><dt>Status</dt><dd>{{ $chapter->statusLabel() }}@if ($chapter->status_changed_at)<span class="muted small"> · {{ $chapter->status_changed_at->format('M j, Y') }}</span>@endif</dd></div>
            </dl>
        </div>

        <div class="card lc-card">
            <header class="ua-card-head">
                <h2>@include('partials.icon', ['name' => 'shield'])Actions</h2>
            </header>

            @foreach ($visible as $action => $info)
                <div @class(['lc-action', 'chapter-action-danger' => $action === 'delete'])>
                    <div class="lc-action-text">
                        <strong>{{ $info['label'] }}</strong>
                        <p class="muted small">{{ $describe[$action] }}</p>
                        @foreach ($info['blockers'] as $blocker)
                            <p class="lc-why" @if ($loop->first) id="why-{{ $action }}" @endif>@include('partials.icon', ['name' => 'lock']){{ $blocker }}</p>
                        @endforeach
                        @if ($info['allowed'])
                            @foreach ($info['warnings'] as $warning)
                                <p class="muted small chapter-warning">@include('partials.icon', ['name' => 'alert']){{ $warning }}</p>
                            @endforeach
                        @elseif ($action === 'delete')
                            <p class="muted small">Deactivate or archive the chapter instead: its history is kept and it takes on no new work.</p>
                        @endif
                    </div>

                    @if (! $info['allowed'])
                        <button class="btn btn-sm {{ $style[$action] }}" type="button" disabled aria-describedby="why-{{ $action }}">@include('partials.icon', ['name' => $icons[$action]]){{ $info['label'] }}</button>
                    @elseif (in_array($action, \App\Services\ChapterGovernance::NEEDS_REASON, true))
                        <details class="lc-cancel" @if ($errors->has('status_reason') && old('reason_for') === $action) open @endif>
                            <summary class="btn btn-sm {{ $style[$action] }}">@include('partials.icon', ['name' => $icons[$action]]){{ $info['label'] }}…</summary>
                            <form method="POST" action="{{ route('admin.chapters.transition', [$chapter, $action]) }}" data-confirm="{{ $confirmText($verbs[$action][0], $info) }}" data-confirm-action="{{ $verbs[$action][1] }}">
                                @csrf
                                <input type="hidden" name="reason_for" value="{{ $action }}">
                                <div class="field">
                                    <label for="reason-{{ $action }}">Reason</label>
                                    <textarea id="reason-{{ $action }}" name="status_reason" required minlength="10" maxlength="1000" rows="3" placeholder="{{ $action === 'archive' ? 'e.g. Merged into the South East Asia chapter in December 2026.' : 'e.g. Paused while the regional board is re-elected.' }}">{{ old('reason_for') === $action ? old('status_reason') : '' }}</textarea>
                                    <div class="hint">Kept with the chapter and in the audit log.</div>
                                    @if (old('reason_for') === $action)
                                        @error('status_reason') <div class="error">{{ $message }}</div> @enderror
                                    @endif
                                </div>
                                <button class="btn btn-sm {{ $style[$action] ?: 'btn-primary' }}" type="submit">@include('partials.icon', ['name' => $icons[$action]]){{ $info['label'] }}</button>
                            </form>
                        </details>
                    @elseif ($action === 'delete')
                        <form method="POST" action="{{ route('admin.chapters.destroy', $chapter) }}" data-confirm="{{ $confirmText($verbs['delete'][0], $info) }}" data-confirm-action="{{ $verbs['delete'][1] }}">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-sm btn-danger" type="submit">@include('partials.icon', ['name' => 'trash']){{ $info['label'] }}</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('admin.chapters.transition', [$chapter, $action]) }}" data-confirm="{{ $confirmText($verbs[$action][0], $info) }}" data-confirm-action="{{ $verbs[$action][1] }}">
                            @csrf
                            <button class="btn btn-sm {{ $style[$action] }}" type="submit">@include('partials.icon', ['name' => $icons[$action]]){{ $info['label'] }}</button>
                        </form>
                    @endif
                </div>
            @endforeach
        </div>
    </section>

    <section class="lc-grid" aria-label="People and events">
        <div class="card lc-card">
            <header class="ua-card-head">
                <h2>@include('partials.icon', ['name' => 'user'])Chapter managers</h2>
                <a class="btn btn-ghost btn-sm" href="{{ route('admin.users.index', ['q' => '', 'role' => \App\Models\User::ROLE_MANAGER]) }}">All managers @include('partials.icon', ['name' => 'arrow'])</a>
            </header>
            @forelse ($chapter->managers as $manager)
                <div class="chapter-person">
                    <div>
                        <strong>{{ $manager->name }}</strong>
                        <div class="muted small">{{ $manager->email }}</div>
                    </div>
                    @if ($manager->isActive())
                        <span class="badge badge-active">Active</span>
                    @else
                        <span class="badge badge-deactivated">Deactivated</span>
                    @endif
                </div>
            @empty
                <p class="muted small">No manager is assigned. Without one, only administrators can run this chapter's events.</p>
            @endforelse

            @if ($managerOptions->isNotEmpty())
                <form method="POST" action="{{ route('admin.chapters.managers.store', $chapter) }}" class="chapter-assign" data-confirm="Make this person a manager of {{ $chapter->name }}? They move from the chapter they manage now." data-confirm-action="Assign manager">
                    @csrf
                    <div class="field">
                        <label for="manager_id">Assign a manager</label>
                        <select id="manager_id" name="manager_id" required>
                            <option value="">Choose a chapter manager</option>
                            @foreach ($managerOptions as $option)
                                <option value="{{ $option->id }}">{{ $option->name }} ({{ $option->chapter ? 'now '.$option->chapter->code : 'no chapter' }})</option>
                            @endforeach
                        </select>
                        <div class="hint">Accounts with the Chapter Manager role. To give someone that role, use User management.</div>
                        @error('manager_id') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'plus'])Assign manager</button>
                </form>
            @elseif (! $chapter->isActive())
                <p class="muted small">Managers can be assigned while the chapter is active.</p>
            @endif
        </div>

        <div class="card lc-card">
            <header class="ua-card-head">
                <h2>@include('partials.icon', ['name' => 'calendar'])Latest events</h2>
                <a class="btn btn-ghost btn-sm" href="{{ route('manage.events.index', ['chapter' => $chapter->id]) }}">All events @include('partials.icon', ['name' => 'arrow'])</a>
            </header>
            @forelse ($events as $event)
                <div class="chapter-person">
                    <div>
                        <a href="{{ route('manage.events.show', $event) }}"><strong>{{ $event->title }}</strong></a>
                        <div class="muted small">{{ $event->starts_at->format('M j, Y') }}@if ($event->parent) · part of {{ $event->parent->title }}@endif</div>
                    </div>
                    <span class="badge badge-phase-{{ $event->phase() }}">{{ $event->phaseLabel() }}</span>
                </div>
            @empty
                <p class="muted small">No events yet.</p>
            @endforelse
        </div>
    </section>

    <section class="card lc-history" aria-labelledby="chapter-history-title">
        <header class="ua-card-head">
            <h2 id="chapter-history-title">@include('partials.icon', ['name' => 'clock'])Chapter history</h2>
            <a class="btn btn-ghost btn-sm" href="{{ route('admin.audit-log', ['q' => $chapter->name]) }}">Full audit log @include('partials.icon', ['name' => 'arrow'])</a>
        </header>
        @if ($history->isEmpty())
            <p class="muted small">No recorded changes yet.</p>
        @else
            <ol class="lc-timeline">
                @foreach ($history as $entry)
                    <li>
                        <time datetime="{{ $entry->created_at->toIso8601String() }}">{{ $entry->created_at->format('M j, Y g:i A') }}</time>
                        <div>
                            <strong>{{ $entry->actionLabel() }}</strong>
                            @if ($entry->status !== AuditLog::SUCCESS)
                                <span class="badge badge-cancelled">{{ $entry->statusLabel() }}</span>
                            @endif
                            <div class="muted small">{{ $entry->description }}</div>
                            <div class="muted small">{{ $entry->user?->name ?? 'System' }}</div>
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>
@endsection
