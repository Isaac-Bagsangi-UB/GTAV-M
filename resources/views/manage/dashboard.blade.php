@extends('layouts.app')

@section('title', 'Dashboard')
@section('noindex', '1')

@php
    $me = auth()->user();
    $isAdmin = $me->isAdmin();
    $firstName = collect(explode(' ', $me->name))->first(fn ($word) => ! str_ends_with($word, '.')) ?? $me->name;
    $scope = $chapter?->name ?? 'all chapters';

    /**
     * A small trend line through the monthly points, as an SVG path inside a 120 × 40 box.
     *
     * @param  list<float|int>  $points
     * @return array{line: string, area: string}
     */
    $spark = function (array $points): array {
        $max = max(1, max($points ?: [0]));
        $step = count($points) > 1 ? 120 / (count($points) - 1) : 120;
        $coords = [];
        foreach ($points as $i => $value) {
            $coords[] = round($i * $step, 1).','.round(36 - ($value / $max) * 30, 1);
        }
        $line = 'M'.implode(' L', $coords);

        return ['line' => $line, 'area' => $line.' L120,40 L0,40 Z'];
    };

    // The overview chart: registrations and check-ins per month on one scale with round gridlines.
    $chartMax = max(1, max(array_merge(array_column($series, 'registrations'), array_column($series, 'attendance'))));
    $magnitude = 10 ** max(0, strlen((string) $chartMax) - 1);
    $chartTop = (int) (ceil($chartMax / $magnitude) * $magnitude);
    $chart = ['w' => 640, 'h' => 250, 'left' => 44, 'right' => 16, 'top' => 14, 'bottom' => 30];
    $plotW = $chart['w'] - $chart['left'] - $chart['right'];
    $plotH = $chart['h'] - $chart['top'] - $chart['bottom'];
    $x = fn (int $i) => round($chart['left'] + (count($series) > 1 ? $i * $plotW / (count($series) - 1) : $plotW / 2), 1);
    $y = fn (float $value) => round($chart['top'] + $plotH - ($value / $chartTop) * $plotH, 1);
    $lines = [];
    foreach (['registrations', 'attendance'] as $metric) {
        $lines[$metric] = collect($series)->map(fn ($month, $i) => $x($i).','.$y($month[$metric]))->implode(' ');
    }
    $shortCount = fn (int $value) => $value >= 1000 ? rtrim(rtrim(number_format($value / 1000, 1), '0'), '.').'k' : (string) $value;

    $activityIcons = ['auth' => 'user', 'event' => 'calendar', 'registration' => 'ticket', 'gate' => 'scan', 'checkin' => 'scan',
        'report' => 'chart', 'user' => 'users', 'chapter' => 'building', 'material' => 'file', 'profile' => 'user'];
    $stateLabels = ['open' => 'Open', 'not_open' => 'Opens soon', 'closed' => 'Closed', 'full' => 'Sold out', 'ended' => 'Ended', 'unavailable' => 'Draft'];
@endphp

@section('content')
    {{-- Welcome banner: who is signed in, what the figures cover, today's date and (for administrators) the chapter picker. --}}
    <section class="db-hero">
        <div>
            <h1>Welcome back, <span>{{ $firstName }}</span></h1>
            <p>Here is what is happening across {{ $scope }} today.</p>
        </div>
        <div class="db-hero-tools">
            <span class="db-chip">@include('partials.icon', ['name' => 'calendar']){{ now()->format('M j, Y') }}</span>
            @if ($isAdmin)
                <form method="GET" action="{{ route('manage.dashboard') }}" class="db-chapter">
                    @if ($months !== 6)
                        <input type="hidden" name="months" value="{{ $months }}">
                    @endif
                    <label class="sr-only" for="db-chapter">Chapter</label>
                    @include('partials.icon', ['name' => 'globe'])
                    <select id="db-chapter" name="chapter" data-autosubmit>
                        <option value="">All chapters</option>
                        @foreach ($chapters as $option)
                            <option value="{{ $option->id }}" @selected($chapterId === $option->id)>{{ $option->name }}</option>
                        @endforeach
                    </select>
                </form>
            @endif
        </div>
    </section>

    {{-- Headline figures, each with its change against the 30 days before and a small monthly trend line. --}}
    <div class="db-kpis">
        @foreach ($kpis as $kpi)
            @php
                $path = $spark($kpi['points']);
            @endphp
            <article class="db-kpi">
                <span class="db-kpi-icon">@include('partials.icon', ['name' => $kpi['icon']])</span>
                <div class="db-kpi-text">
                    <h2>{{ $kpi['label'] }}</h2>
                    <strong>{{ $kpi['value'] }}</strong>
                    <p>
                        @if ($kpi['change'] !== null)
                            <span @class(['db-change', 'is-down' => $kpi['change'] < 0])>@include('partials.icon', ['name' => $kpi['change'] < 0 ? 'down' : 'up']){{ $kpi['change'] > 0 ? '+' : '' }}{{ $kpi['change'] }}%</span>
                        @endif
                        {{ $kpi['note'] }}
                    </p>
                </div>
                <svg class="db-spark" viewBox="0 0 120 40" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                    <path class="db-spark-area" d="{{ $path['area'] }}"/>
                    <path class="db-spark-line" d="{{ $path['line'] }}"/>
                </svg>
            </article>
        @endforeach
    </div>

    <div class="db-row db-row-main">
        {{-- Registrations against check-ins, month by month. --}}
        <section class="db-panel db-overview" aria-labelledby="db-overview-title">
            <header class="db-panel-head">
                <h2 id="db-overview-title">@include('partials.icon', ['name' => 'chart'])Event overview</h2>
                <form method="GET" action="{{ route('manage.dashboard') }}" class="db-period">
                    @if ($chapterId && $isAdmin)
                        <input type="hidden" name="chapter" value="{{ $chapterId }}">
                    @endif
                    <label class="sr-only" for="db-months">Period</label>
                    <select id="db-months" name="months" data-autosubmit>
                        @foreach (\App\Http\Controllers\Manage\DashboardController::PERIODS as $value => $label)
                            <option value="{{ $value }}" @selected($months === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </form>
            </header>
            <ul class="db-legend">
                <li><span class="db-key db-key-reg"></span>Registrations</li>
                <li><span class="db-key db-key-att"></span>Checked in</li>
            </ul>
            <svg class="db-chart" viewBox="0 0 {{ $chart['w'] }} {{ $chart['h'] }}" role="img"
                 aria-label="Registrations and check-ins per month, {{ $series[0]['label'] }} to {{ end($series)['label'] }}">
                @foreach (range(0, 4) as $step)
                    @php
                        $value = $chartTop / 4 * $step;
                    @endphp
                    <line class="db-grid" x1="{{ $chart['left'] }}" x2="{{ $chart['w'] - $chart['right'] }}" y1="{{ $y($value) }}" y2="{{ $y($value) }}"/>
                    <text class="db-axis" x="{{ $chart['left'] - 10 }}" y="{{ $y($value) + 4 }}" text-anchor="end">{{ $shortCount((int) $value) }}</text>
                @endforeach
                <polygon class="db-area" points="{{ $x(0) }},{{ $y(0) }} {{ $lines['registrations'] }} {{ $x(count($series) - 1) }},{{ $y(0) }}"/>
                <polyline class="db-line db-line-att" points="{{ $lines['attendance'] }}"/>
                <polyline class="db-line db-line-reg" points="{{ $lines['registrations'] }}"/>
                @foreach ($series as $i => $month)
                    <circle class="db-dot db-dot-att" cx="{{ $x($i) }}" cy="{{ $y($month['attendance']) }}" r="4"><title>{{ $month['label'] }}: {{ $month['attendance'] }} checked in</title></circle>
                    <circle class="db-dot db-dot-reg" cx="{{ $x($i) }}" cy="{{ $y($month['registrations']) }}" r="4.5"><title>{{ $month['label'] }}: {{ $month['registrations'] }} registrations</title></circle>
                    <text class="db-axis" x="{{ $x($i) }}" y="{{ $chart['h'] - 8 }}" text-anchor="middle">{{ $month['label'] }}</text>
                @endforeach
            </svg>
        </section>

        {{-- The next three published events. --}}
        <section class="db-panel" aria-labelledby="db-upcoming-title">
            <header class="db-panel-head">
                <h2 id="db-upcoming-title">@include('partials.icon', ['name' => 'calendar'])Upcoming events</h2>
                <a class="link-icon" href="{{ route('manage.events.index') }}">View all @include('partials.icon', ['name' => 'arrow'])</a>
            </header>
            @if ($upcoming->isEmpty())
                <p class="muted small">No published events coming up. <a href="{{ route('manage.events.create') }}">Create one</a>.</p>
            @else
                <ul class="db-events">
                    @foreach ($upcoming as $event)
                        @php
                            $state = $event->registrationState();
                        @endphp
                        <li>
                            <a href="{{ route('manage.events.show', $event) }}">
                                <span class="db-thumb">@include('partials.event-cover', ['event' => $event, 'variant' => 'thumb'])</span>
                                <span class="db-event-text">
                                    <strong>{{ $event->title }}</strong>
                                    <span>@include('partials.icon', ['name' => 'calendar']){{ $event->dateRange() }}</span>
                                    <span>@include('partials.icon', ['name' => 'pin']){{ $event->venue }}{{ $event->city ? ', '.$event->city : '' }}</span>
                                </span>
                                <span @class(['db-state', 'is-open' => $state === 'open'])>{{ $stateLabels[$state] }}</span>
                                <span class="db-go">@include('partials.icon', ['name' => 'next'])</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <div class="db-row db-row-three">
        {{-- Where the tickets are. --}}
        <section class="db-panel" aria-labelledby="db-breakdown-title">
            <header class="db-panel-head">
                <h2 id="db-breakdown-title">@include('partials.icon', ['name' => 'pin']){{ $breakdown['title'] }}</h2>
                <a class="link-icon" href="{{ route('manage.reports.index') }}">Reports @include('partials.icon', ['name' => 'arrow'])</a>
            </header>
            @if (collect($breakdown['items'])->sum('value') === 0)
                <p class="muted small">No registrations yet.</p>
            @else
                <ul class="db-bars">
                    @foreach ($breakdown['items'] as $item)
                        <li>
                            @if ($item['url'])
                                <a href="{{ $item['url'] }}">{{ $item['label'] }}</a>
                            @else
                                <span>{{ $item['label'] }}</span>
                            @endif
                            <span class="db-bar" role="img" aria-label="{{ $item['share'] }}% of registrations"><span style="width: {{ $item['share'] }}%"></span></span>
                            <span class="db-bar-value">{{ number_format($item['value']) }} <em>({{ round($item['share']) }}%)</em></span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- The jobs people come here to do. --}}
        <section class="db-panel" aria-labelledby="db-actions-title">
            <header class="db-panel-head">
                <h2 id="db-actions-title">@include('partials.icon', ['name' => 'grid'])Quick actions</h2>
            </header>
            <div class="db-actions">
                <a href="{{ route('manage.events.create') }}">@include('partials.icon', ['name' => 'calendar'])<span>Create event</span></a>
                <a href="{{ route('manage.events.index') }}">@include('partials.icon', ['name' => 'list'])<span>Manage events</span></a>
                <a href="{{ route('manage.reports.index') }}">@include('partials.icon', ['name' => 'chart'])<span>Generate reports</span></a>
                @if ($isAdmin)
                    <a href="{{ route('admin.matrix', array_filter(['chapter' => $chapterId])) }}">@include('partials.icon', ['name' => 'layers'])<span>Participation</span></a>
                @else
                    <a href="{{ route('events.index') }}">@include('partials.icon', ['name' => 'compass'])<span>Browse events</span></a>
                @endif
            </div>
        </section>

        {{-- The latest entries from the audit log. --}}
        <section class="db-panel" aria-labelledby="db-activity-title">
            <header class="db-panel-head">
                <h2 id="db-activity-title">@include('partials.icon', ['name' => 'clock'])Recent activity</h2>
                @if ($isAdmin)
                    <a class="link-icon" href="{{ route('admin.audit-log') }}">View all @include('partials.icon', ['name' => 'arrow'])</a>
                @endif
            </header>
            @if ($activity->isEmpty())
                <p class="muted small">Nothing recorded yet.</p>
            @else
                <ul class="db-activity">
                    @foreach ($activity as $entry)
                        <li>
                            <span class="db-activity-icon">@include('partials.icon', ['name' => $activityIcons[$entry->group()] ?? 'list'])</span>
                            <span class="db-activity-text" title="{{ $entry->description }}">{{ $entry->description }}</span>
                            <time datetime="{{ $entry->created_at->toIso8601String() }}">{{ $entry->created_at->diffForHumans(null, true, true) }}</time>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    {{-- The full list, folded away: every event with its sub-events, tickets, check-ins and revenue. --}}
    <details class="db-panel db-all-events">
        <summary>
            <h2>@include('partials.icon', ['name' => 'list'])All events and sub-events <em>{{ $topLevel->count() }}</em></h2>
            @include('partials.icon', ['name' => 'chevron', 'class' => 'db-all-chevron'])
        </summary>
        @if ($topLevel->isEmpty())
            <div class="empty">No events yet. <a href="{{ route('manage.events.create') }}">Create the first one</a>.</div>
        @else
            <p class="muted small">Each event's row shows its own tickets. "With sub-events" adds the workshops and sessions inside it.</p>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Event</th>
                            <th>Date</th>
                            <th>Status</th>
                            <th class="num">Tickets</th>
                            <th class="num">Checked in</th>
                            <th class="num">Revenue</th>
                            <th class="num">With sub-events</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($topLevel as $event)
                            @php
                                $subs = $children->get($event->id, collect());
                                $rollup = (float) $event->revenue + $subs->sum(fn ($s) => (float) $s->revenue);
                            @endphp
                            <tr>
                                <td>
                                    <a href="{{ route('manage.events.show', $event) }}"><strong>{{ $event->title }}</strong></a>
                                    <div class="muted small">{{ $event->chapter->code }} · {{ $event->typeLabel() }}</div>
                                </td>
                                <td class="nowrap">{{ $event->starts_at->format('M j, Y') }}</td>
                                <td><span class="badge badge-phase-{{ $event->phase() }}">{{ $event->phaseLabel() }}</span></td>
                                <td class="num">{{ number_format($event->confirmed_registrations_count) }} / {{ number_format($event->capacity) }}</td>
                                <td class="num">{{ number_format($event->checked_in_count) }}</td>
                                <td class="num">${{ number_format((float) $event->revenue, 2) }}</td>
                                <td class="num"><strong>${{ number_format($rollup, 2) }}</strong></td>
                            </tr>
                            @foreach ($subs as $sub)
                                <tr class="child">
                                    <td>@include('partials.icon', ['name' => 'next']) <a href="{{ route('manage.events.show', $sub) }}">{{ $sub->title }}</a></td>
                                    <td class="nowrap">{{ $sub->starts_at->format('M j, Y') }}</td>
                                    <td><span class="badge badge-phase-{{ $sub->phase() }}">{{ $sub->phaseLabel() }}</span></td>
                                    <td class="num">{{ number_format($sub->confirmed_registrations_count) }} / {{ number_format($sub->capacity) }}</td>
                                    <td class="num">{{ number_format($sub->checked_in_count) }}</td>
                                    <td class="num">${{ number_format((float) $sub->revenue, 2) }}</td>
                                    <td></td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </details>
@endsection
