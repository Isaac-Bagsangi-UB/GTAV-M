<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Services\ChapterReportService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * The management dashboard: headline figures with their trend, registrations against attendance by month,
 * the next events, registrations by chapter (or by event type inside one chapter), quick actions and recent activity.
 * Administrators see every chapter (or pick one); chapter managers see their own.
 */
class DashboardController extends Controller
{
    /**
     * The periods the overview chart can show, in months.
     *
     * @var array<int, string>
     */
    public const PERIODS = [6 => 'Last 6 months', 12 => 'Last 12 months'];

    public function index(Request $request, ChapterReportService $reports): View
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            $chapterId = $request->integer('chapter') ?: null;
        } else {
            abort_unless($user->chapter_id, 403, 'Your account is not assigned to a chapter yet. Ask an administrator.');
            $chapterId = $user->chapter_id;
        }
        $months = array_key_exists($request->integer('months'), self::PERIODS) ? $request->integer('months') : 6;

        $rows = $reports->chapters($chapterId);
        $totals = $reports->totals($rows);

        // Top-level events with their sub-events nested underneath (the full list at the bottom of the page).
        $events = $reports->eventsQuery($chapterId)->orderByDesc('starts_at')->get();
        $children = $events->whereNotNull('parent_id')->groupBy('parent_id');
        $topLevel = $events->whereNull('parent_id')->values();

        $registrations = $this->registrations($chapterId, now()->subMonths(12)->startOfMonth());
        $series = $this->monthlySeries($registrations, $events, $months);

        return view('manage.dashboard', [
            'rows' => $rows,
            'totals' => $totals,
            'topLevel' => $topLevel,
            'children' => $children,
            'chapters' => $user->isAdmin() ? Chapter::orderBy('name')->get() : collect(),
            'chapterId' => $chapterId,
            'chapter' => $chapterId ? Chapter::find($chapterId) : null,
            'months' => $months,
            'series' => $series,
            'kpis' => $this->kpis($totals, $registrations, $events, $series),
            'upcoming' => $events->filter(fn (Event $e) => $e->status === 'published' && $e->ends_at->isFuture())->sortBy('starts_at')->take(3)->values(),
            'breakdown' => $this->breakdown($chapterId, $rows, $events),
            'activity' => $this->activity($chapterId),
        ]);
    }

    /**
     * Confirmed registrations since a date, in the chapter (or everywhere), with just the columns the charts need.
     *
     * @return Collection<int, Registration>
     */
    private function registrations(?int $chapterId, CarbonImmutable|\DateTimeInterface $since): Collection
    {
        return Registration::query()
            // Tickets (confirmed) for the counts, plus every received payment for the money, refunded or not.
            ->where(fn (Builder $q) => $q->where('status', Registration::CONFIRMED)->orWhereIn('payment_status', Registration::COLLECTED))
            ->where(fn (Builder $q) => $q->where('created_at', '>=', $since)->orWhere('checked_in_at', '>=', $since))
            ->when($chapterId, fn (Builder $q) => $q->whereHas('event', fn (Builder $e) => $e->where('chapter_id', $chapterId)))
            ->withExists(['event as event_cancelled' => fn (Builder $e) => $e->where('status', 'cancelled')])
            ->get(['id', 'event_id', 'status', 'payment_status', 'amount_paid', 'refunded_amount', 'created_at', 'checked_in_at']);
    }

    /**
     * Ticket revenue of these registrations: money received and kept (paid less refunded). A cancelled event
     * recognises no revenue; its payments stay on record.
     *
     * @param  Collection<int, Registration>  $registrations
     */
    private function revenue(Collection $registrations): float
    {
        return round((float) $registrations->reject(fn (Registration $r) => (bool) $r->event_cancelled)->sum(fn (Registration $r) => $r->netCollected()), 2);
    }

    /**
     * Only the valid tickets among these registrations, for counting.
     *
     * @param  Collection<int, Registration>  $registrations
     * @return Collection<int, Registration>
     */
    private function tickets(Collection $registrations): Collection
    {
        return $registrations->where('status', Registration::CONFIRMED);
    }

    /**
     * Registrations, check-ins, revenue and events per calendar month, oldest first, ending with this month.
     *
     * @param  Collection<int, Registration>  $registrations
     * @param  Collection<int, Event>  $events
     * @return list<array{key: string, label: string, registrations: int, attendance: int, revenue: float, events: int}>
     */
    private function monthlySeries(Collection $registrations, Collection $events, int $months): array
    {
        $series = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $month = now()->startOfMonth()->subMonths($i);
            $key = $month->format('Y-m');
            $created = $registrations->filter(fn (Registration $r) => $r->created_at?->format('Y-m') === $key);
            $series[] = [
                'key' => $key,
                'label' => $month->format('M'),
                'registrations' => $this->tickets($created)->count(),
                'attendance' => $this->tickets($registrations)->filter(fn (Registration $r) => $r->checked_in_at?->format('Y-m') === $key)->count(),
                'revenue' => $this->revenue($created),
                'events' => $events->filter(fn (Event $e) => $e->starts_at->format('Y-m') === $key)->count(),
            ];
        }

        return $series;
    }

    /**
     * The four headline cards: value, a short true trend line and the monthly points for the small trend chart.
     *
     * @param  array<string, mixed>  $totals
     * @param  Collection<int, Registration>  $registrations
     * @param  Collection<int, Event>  $events
     * @param  list<array<string, mixed>>  $series
     * @return list<array{label: string, value: string, icon: string, change: ?float, note: string, points: list<float>}>
     */
    private function kpis(array $totals, Collection $registrations, Collection $events, array $series): array
    {
        $recent = now()->subDays(30);
        $before = now()->subDays(60);
        $inWindow = fn (?\DateTimeInterface $at, $from, $to) => $at !== null && $at >= $from && $at < $to;

        $created = fn ($from, $to) => $registrations->filter(fn (Registration $r) => $inWindow($r->created_at, $from, $to));
        $checkedIn = fn ($from, $to) => $this->tickets($registrations)->filter(fn (Registration $r) => $inWindow($r->checked_in_at, $from, $to))->count();
        $nextMonth = $events->filter(fn (Event $e) => $e->status === 'published' && $e->starts_at->between(now(), now()->addDays(30)))->count();

        return [
            [
                'label' => 'Total events', 'icon' => 'calendar', 'value' => number_format($totals['events']),
                'change' => null, 'note' => $nextMonth.' starting in the next 30 days',
                'points' => array_column($series, 'events'),
            ],
            [
                'label' => 'Registrations', 'icon' => 'users', 'value' => number_format($totals['tickets']),
                'change' => $this->change($this->tickets($created($recent, now()))->count(), $this->tickets($created($before, $recent))->count()),
                'note' => number_format($this->tickets($created($recent, now()))->count()).' in the last 30 days',
                'points' => array_column($series, 'registrations'),
            ],
            [
                'label' => 'Ticket revenue', 'icon' => 'coins', 'value' => '$'.number_format($totals['revenue'], 0),
                'change' => $this->change($this->revenue($created($recent, now())), $this->revenue($created($before, $recent))),
                'note' => '$'.number_format($this->revenue($created($recent, now())), 0).' in the last 30 days',
                'points' => array_column($series, 'revenue'),
            ],
            [
                'label' => 'Checked in', 'icon' => 'scan', 'value' => number_format($totals['checked_in']),
                'change' => $this->change($checkedIn($recent, now()), $checkedIn($before, $recent)),
                'note' => $totals['attendance_rate'].'% turnout so far',
                'points' => array_column($series, 'attendance'),
            ],
        ];
    }

    /** Percent change from the previous 30 days, or null when there is nothing to compare with. */
    private function change(float $current, float $previous): ?float
    {
        return $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null;
    }

    /**
     * Where the tickets are: by chapter across all chapters, or by event type inside one chapter.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, Event>  $events
     * @return array{title: string, items: list<array{label: string, value: int, share: float, url: ?string}>}
     */
    private function breakdown(?int $chapterId, Collection $rows, Collection $events): array
    {
        if ($chapterId === null) {
            $items = $rows->map(fn (array $row) => ['label' => $row['name'], 'value' => $row['tickets'], 'url' => route('manage.dashboard', ['chapter' => $row['id']])]);
            $title = 'Registrations by chapter';
        } else {
            $items = $events->groupBy('type')->map(fn (Collection $group, string $type) => [
                'label' => Event::TYPES[$type] ?? ucfirst($type), 'value' => (int) $group->sum('confirmed_registrations_count'), 'url' => null,
            ])->values();
            $title = 'Registrations by event type';
        }

        $total = max(1, $items->sum('value'));

        return [
            'title' => $title,
            'items' => $items->sortByDesc('value')->take(5)->map(fn (array $item) => $item + ['share' => round($item['value'] / $total * 100, 1)])->values()->all(),
        ];
    }

    /**
     * The latest audit-log entries: everyone's for an administrator viewing all chapters, otherwise the chapter's people.
     *
     * @return Collection<int, AuditLog>
     */
    private function activity(?int $chapterId): Collection
    {
        return AuditLog::query()
            ->with('user')
            ->when($chapterId, fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->where('chapter_id', $chapterId)))
            ->latest()
            ->take(5)
            ->get();
    }
}
