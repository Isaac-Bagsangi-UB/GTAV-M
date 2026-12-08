@extends('layouts.app')

@section('title', 'Audit Logs')
@section('noindex', '1')

@use('App\Models\AuditLog')
@use('App\Models\User')

@php
    // Every card and chip is a plain link that changes some filters and keeps the rest.
    $link = function (array $change) use ($filters): string {
        $query = array_merge($filters, $change);
        $query['security'] = ! empty($query['security']) ? 1 : null;

        return route('admin.audit-log', array_filter($query, fn ($value) => $value !== null && $value !== '' && $value !== false));
    };
    $narrowed = $filters['q'] !== '' || collect($filters)->except('q')->filter()->isNotEmpty();
    $moreActive = count(array_filter([$filters['user'], $filters['role'], $filters['module'], $filters['action'], $filters['status']]));
    $percent = fn (int $part): string => $stats['total'] > 0 ? round($part / $stats['total'] * 100, 1).'%' : '0%';
    $cards = [
        [
            'label' => 'Total Activities', 'icon' => 'list', 'value' => $stats['total'], 'tone' => 'gold',
            'detail' => 'Across '.$stats['modules'].' '.Str::plural('module', $stats['modules']),
            'href' => $link(['status' => null, 'security' => false]), 'active' => ! $filters['status'] && ! $filters['security'],
        ],
        [
            'label' => 'Successful Activities', 'icon' => 'check', 'value' => $stats['successful'], 'tone' => 'green',
            'detail' => $percent($stats['successful']).' of activities',
            'href' => $link(['status' => AuditLog::SUCCESS, 'security' => false]), 'active' => $filters['status'] === AuditLog::SUCCESS,
        ],
        [
            'label' => 'Failed Activities', 'icon' => 'close', 'value' => $stats['unsuccessful'], 'tone' => 'red',
            'detail' => number_format($stats['failed']).' failed · '.number_format($stats['denied']).' denied',
            'href' => $link(['status' => AuditLog::FAILED, 'security' => false]), 'active' => $filters['status'] === AuditLog::FAILED,
        ],
        [
            'label' => 'Security Events', 'icon' => 'shield', 'value' => $stats['security'], 'tone' => 'amber',
            'detail' => number_format($stats['failed_sign_ins']).' failed sign-ins · '.number_format($stats['denied']).' access denied',
            'href' => $link(['security' => true, 'status' => null]), 'active' => $filters['security'],
        ],
    ];
    $timezone = config('app.timezone');
@endphp

@section('content')
    <div class="page-head al-head">
        <div>
            <div class="eyebrow">Administration</div>
            <h1>Audit Logs</h1>
            <p class="al-lead">Monitor, review, and track activities performed across the GTAV-M platform.</p>
        </div>
        <div class="al-head-actions">
            <a class="btn btn-sm" href="{{ request()->fullUrl() }}" data-refresh>@include('partials.icon', ['name' => 'refresh'])Refresh</a>
            <a class="btn btn-sm btn-primary" href="{{ route('admin.audit-log.export', request()->query()) }}" data-export data-download>@include('partials.icon', ['name' => 'download'])Export Logs</a>
        </div>
    </div>

    @if ($ignored)
        <div class="flash flash-error" role="alert">
            Some filters were not valid and were ignored: {{ implode(', ', $ignored) }}.
        </div>
    @endif

    {{-- Headline counts for whatever the filters match; each card applies its filter. --}}
    <nav class="al-stats" aria-label="Summary">
        @foreach ($cards as $card)
            <a @class(['al-stat', 'al-stat-'.$card['tone'], 'is-active' => $card['active']]) href="{{ $card['href'] }}" @if ($card['active']) aria-current="true" @endif>
                <span class="al-stat-icon">@include('partials.icon', ['name' => $card['icon']])</span>
                <span class="al-stat-text">
                    <span class="al-stat-label">{{ $card['label'] }}</span>
                    <strong>{{ number_format($card['value']) }}</strong>
                    <span class="al-stat-detail">{{ $card['detail'] }}</span>
                </span>
            </a>
        @endforeach
    </nav>

    <form class="toolbar al-toolbar" method="GET" data-clean-query action="{{ route('admin.audit-log') }}" role="search" aria-label="Search and filter the audit log">
        @if ($filters['security'])
            <input type="hidden" name="security" value="1">
        @endif
        <div class="toolbar-search">
            @include('partials.icon', ['name' => 'search'])
            <input type="search" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="Search user, action or record" aria-label="Search the audit log">
        </div>
        <div class="al-dates" role="group" aria-label="Date range">
            <label><span>From</span><input type="date" name="from" value="{{ $filters['from'] }}" max="{{ now()->format('Y-m-d') }}"></label>
            <label><span>To</span><input type="date" name="to" value="{{ $filters['to'] }}" max="{{ now()->format('Y-m-d') }}"></label>
        </div>
        @component('partials.filter-more', ['active' => $moreActive, 'remember' => 'audit-filters'])
            <label class="al-filter"><span>User</span>
                <select name="user">
                    <option value="">All users</option>
                    @foreach ($users as $person)
                        <option value="{{ $person->id }}" @selected($filters['user'] === $person->id)>{{ $person->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="al-filter"><span>Role</span>
                <select name="role">
                    <option value="">All roles</option>
                    @foreach (User::ROLES as $value => $label)
                        <option value="{{ $value }}" @selected($filters['role'] === $value)>{{ $label }}</option>
                    @endforeach
                    <option value="guest" @selected($filters['role'] === 'guest')>Not signed in</option>
                </select>
            </label>
            <label class="al-filter"><span>Module</span>
                <select name="module">
                    <option value="">All modules</option>
                    @foreach (AuditLog::MODULES as $value => $label)
                        <option value="{{ $value }}" @selected($filters['module'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="al-filter"><span>Action</span>
                <select name="action">
                    <option value="">All actions</option>
                    @foreach ($actions as $module => $options)
                        <optgroup label="{{ $module }}">
                            @foreach ($options as $value => $label)
                                <option value="{{ $value }}" @selected($filters['action'] === $value)>{{ $label }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
            </label>
            <label class="al-filter"><span>Status</span>
                <select name="status">
                    <option value="">Any status</option>
                    @foreach (AuditLog::STATUSES as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        @endcomponent
        <div class="toolbar-actions al-toolbar-actions">
            <button class="btn btn-primary btn-sm" type="submit">Apply</button>
            @if ($narrowed)
                <a class="ss-filter-clear" href="{{ route('admin.audit-log') }}">@include('partials.icon', ['name' => 'close'])Clear filters</a>
            @endif
        </div>
    </form>

    <div class="al-meta">
        <p>
            @if ($logs->total() > 0)
                Showing <strong>{{ number_format($logs->firstItem()) }}–{{ number_format($logs->lastItem()) }}</strong> of <strong>{{ number_format($logs->total()) }}</strong> {{ Str::plural('activity', $logs->total()) }}{{ $narrowed ? ' matching your filters' : '' }}
            @else
                No activities to show
            @endif
        </p>
        <p class="al-clock">@include('partials.icon', ['name' => 'clock'])Times in {{ $timezone }} · newest first</p>
    </div>

    @if ($logs->isEmpty())
        <div class="empty al-empty">
            @include('partials.icon', ['name' => 'shield', 'class' => 'icon-lg'])
            @if ($narrowed)
                <strong>No activity matches these filters.</strong>
                <span>Try a wider date range or fewer filters.</span>
                <a class="btn btn-sm" href="{{ route('admin.audit-log') }}">@include('partials.icon', ['name' => 'close'])Clear filters</a>
            @else
                <strong>Nothing has been recorded yet.</strong>
                <span>Sign-ins, changes, downloads and refused requests appear here as soon as they happen.</span>
            @endif
        </div>
    @else
        <div class="table-wrap al-table-wrap">
            <table class="table al-table">
                <thead>
                    <tr>
                        <th scope="col">Date &amp; Time</th>
                        <th scope="col">User</th>
                        <th scope="col" class="al-role">Role</th>
                        <th scope="col">Action</th>
                        <th scope="col">Module</th>
                        <th scope="col">Description</th>
                        <th scope="col">Status</th>
                        <th scope="col"><span class="sr-only">Details</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($logs as $log)
                        <tr>
                            <td class="al-when">
                                <time datetime="{{ $log->created_at?->toIso8601String() }}">
                                    {{ $log->created_at?->format('M j, Y') }}
                                    <span>{{ $log->created_at?->format('g:i:s A') }}</span>
                                </time>
                            </td>
                            <td class="al-user">
                                @if ($log->user)
                                    <strong>{{ $log->user->name }}</strong>
                                @else
                                    <span class="muted">Guest</span>
                                @endif
                                <span class="al-user-role">{{ $log->roleLabel() }}</span>
                            </td>
                            <td class="al-role">{{ $log->roleLabel() }}</td>
                            <td class="al-action">{{ $log->actionLabel() }}</td>
                            <td><span class="al-module">{{ $log->moduleLabel(short: true) }}</span></td>
                            <td class="al-desc"><span>{{ $log->description }}</span></td>
                            <td><span class="al-status al-status-{{ $log->status }}">{{ $log->statusLabel() }}</span></td>
                            <td class="right">
                                <a class="btn btn-sm al-view" href="{{ route('admin.audit-log.show', $log) }}" data-audit-detail aria-label="View details of entry {{ $log->id }}">
                                    @include('partials.icon', ['name' => 'eye'])View
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $logs->links() }}
    @endif

    {{-- How the log is kept. Informed by the standards named here; this is not a claim of certification or compliance. --}}
    <details class="db-panel al-policy">
        <summary>@include('partials.icon', ['name' => 'lock'])How this log is kept</summary>
        <div class="al-policy-body">
            <ul>
                <li><strong>What is recorded.</strong> Sign-ins and refused sign-ins, refused requests, account and role changes, chapter and event changes, registrations, entry passes, documents, gate scans and reports, each with its outcome, the affected record and, for changes, the values before and after.</li>
                <li><strong>Append-only.</strong> The website can add entries but cannot edit or delete them. Only Global Event Administrators can view or export them.</li>
                <li><strong>No secrets.</strong> Passwords, tokens and session keys are never written to the log.</li>
                <li><strong>Time.</strong> Entries are stamped by the server clock in {{ $timezone }}.</li>
                <li><strong>Retention.</strong> Entries are kept for {{ number_format($retentionDays) }} days, then removed by a daily scheduled task.</li>
            </ul>
            <p class="muted small">The design follows guidance in ISO/IEC 27001:2022 (Annex A 8.15 Logging, 8.16 Monitoring activities, 8.17 Clock synchronization), NIST SP 800-92 and the OWASP Logging Cheat Sheet. It is not a certification or a claim of full compliance.</p>
        </div>
    </details>

    {{-- Details dialog: filled from the entry's own page, which also works on its own without JavaScript. --}}
    <dialog class="dialog al-dialog" id="audit-dialog" aria-labelledby="audit-dialog-title">
        <div class="al-dialog-head">
            <h2 id="audit-dialog-title">Activity details</h2>
            <button class="btn btn-icon btn-sm" type="button" data-dialog-close aria-label="Close details">@include('partials.icon', ['name' => 'close'])</button>
        </div>
        <div class="al-dialog-body" data-dialog-body aria-live="polite"></div>
    </dialog>
@endsection
