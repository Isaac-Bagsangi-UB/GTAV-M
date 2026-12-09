<?php

namespace App\Services;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Chapter performance tracking: rolls registrations up from
 * sub-events to events to regional chapters.
 */
class ChapterReportService
{
    /**
     * One row per chapter with its status, managers, ticket volume, revenue and attendance.
     *
     * @param  (Closure(Builder): mixed)|null  $scope  extra conditions on the chapters query (search and filters)
     */
    public function chapters(?int $chapterId = null, ?Closure $scope = null): Collection
    {
        $confirmed = fn ($q) => $q->where('registrations.status', Registration::CONFIRMED);
        $received = fn ($q) => $q->whereIn('registrations.payment_status', Registration::COLLECTED);
        // Drafts are not on sale yet, so they count toward neither the event total nor capacity.
        $live = fn ($q) => $q->where('events.status', '!=', 'draft');

        return Chapter::query()
            ->when($chapterId, fn (Builder $q) => $q->whereKey($chapterId))
            ->when($scope, fn (Builder $q) => $scope($q))
            ->with(['managers' => fn ($q) => $q->select('id', 'chapter_id', 'first_name', 'last_name', 'role')->orderBy('first_name')])
            ->withCount(['events' => $live])
            ->withSum(['events as capacity_total' => $live], 'capacity')
            ->withCount(['registrations as tickets' => $confirmed])
            // Attendance is measured only at events that have started: nobody can be scanned in before that.
            ->withCount(['registrations as tickets_started' => fn ($q) => $confirmed($q)->where('events.starts_at', '<=', now())])
            ->withCount(['registrations as checked_in' => fn ($q) => $confirmed($q)->whereNotNull('registrations.checked_in_at')])
            // Money: collected = payments received; refunded = paid back; revenue = what was kept (collected less
            // refunded) at events that went ahead. A cancelled event recognises no revenue; its payments stay on record.
            ->withSum(['registrations as collected' => $received], 'registrations.amount_paid')
            ->withSum(['registrations as refunded' => $received], 'registrations.refunded_amount')
            ->withSum(['registrations as revenue' => fn ($q) => $received($q)->where('events.status', '!=', 'cancelled')], Registration::netCollectedSql())
            ->orderBy('name')
            ->get()
            ->map(fn (Chapter $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'code' => $c->code,
                'region' => $c->region,
                'status' => $c->status,
                'managers' => $c->managers->map->name->all(),
                'created_at' => $c->created_at,
                'events' => (int) $c->events_count,
                'capacity' => (int) $c->capacity_total,
                'tickets' => (int) $c->tickets,
                'tickets_started' => (int) $c->tickets_started,
                'checked_in' => (int) $c->checked_in,
                'collected' => (float) $c->collected,
                'refunded' => (float) $c->refunded,
                'net_collected' => round((float) $c->collected - (float) $c->refunded, 2),
                'revenue' => round((float) $c->revenue, 2),
                'fill_rate' => $c->capacity_total > 0 ? round($c->tickets / $c->capacity_total * 100, 1) : 0.0,
                'attendance_rate' => $c->tickets_started > 0 ? round($c->checked_in / $c->tickets_started * 100, 1) : 0.0,
            ]);
    }

    /** Events query with the same numbers attached to each event. */
    public function eventsQuery(?int $chapterId = null): Builder
    {
        return Event::query()
            ->when($chapterId, fn (Builder $q) => $q->where('chapter_id', $chapterId))
            ->with(['chapter', 'parent'])
            ->withCount([
                'confirmedRegistrations',
                'confirmedRegistrations as checked_in_count' => fn ($q) => $q->whereNotNull('checked_in_at'),
            ])
            ->withSum(['registrations as collected' => fn ($q) => $q->collected()], 'amount_paid')
            ->withSum(['registrations as refunded' => fn ($q) => $q->collected()], 'refunded_amount')
            ->withSum(['registrations as revenue' => fn ($q) => $q->collected(recognisedOnly: true)], Registration::netCollectedSql());
    }

    public function totals(Collection $chapterRows): array
    {
        $tickets = $chapterRows->sum('tickets');
        $capacity = $chapterRows->sum('capacity');
        $checkedIn = $chapterRows->sum('checked_in');
        $ticketsStarted = $chapterRows->sum('tickets_started');

        return [
            'chapters' => $chapterRows->count(),
            'events' => $chapterRows->sum('events'),
            'tickets' => $tickets,
            'capacity' => $capacity,
            'tickets_started' => $ticketsStarted,
            'checked_in' => $checkedIn,
            'collected' => $chapterRows->sum('collected'),
            'refunded' => $chapterRows->sum('refunded'),
            'net_collected' => $chapterRows->sum('net_collected'),
            'revenue' => $chapterRows->sum('revenue'),
            'fill_rate' => $capacity > 0 ? round($tickets / $capacity * 100, 1) : 0.0,
            'attendance_rate' => $ticketsStarted > 0 ? round($checkedIn / $ticketsStarted * 100, 1) : 0.0,
        ];
    }
}
