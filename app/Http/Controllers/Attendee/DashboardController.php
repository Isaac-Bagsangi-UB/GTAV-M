<?php

namespace App\Http\Controllers\Attendee;

use App\Http\Controllers\Controller;
use App\Models\Material;
use App\Models\Registration;
use App\Models\User;
use App\Support\SignalPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;

/**
 * The Corporate Attendee's own area: the dashboard, valid tickets, certificates and workshop materials.
 * Everything is read through $request->user()->registrations(), so nobody ever sees another person's records.
 *
 * Counting rules, shared by every card and list here:
 *  - a registration counts while it holds a seat (pending payment or confirmed), never once cancelled;
 *  - a ticket is valid only when confirmed, for an event that is not cancelled and has not ended;
 *  - a certificate exists for confirmed registrations that were checked in, once the event has ended.
 */
class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $upcoming = $this->active($user)
            ->whereHas('event', fn (Builder $q) => $q->where('ends_at', '>', now()))
            ->with(['event' => fn ($q) => $q->with('chapter')->withCount(['publishedMaterials as materials_count'])])
            ->get()
            ->sortBy(fn (Registration $r) => $r->event->starts_at)
            ->values();

        // Participation, from events that have already ended: attended means scanned in at the gate.
        $finished = $this->confirmed($user)->whereHas('event', fn (Builder $q) => $q->where('ends_at', '<=', now()));
        $attended = (clone $finished)->whereNotNull('checked_in_at')->count();
        $finishedCount = (clone $finished)->count();

        $notifications = $user->notifications()->limit(6)->get()
            ->map(fn (DatabaseNotification $n) => SignalPresenter::present($n));

        return view('attendee.dashboard', [
            'user' => $user,
            'counts' => [
                'registrations' => $this->active($user)->count(),
                'tickets' => $this->validTickets($user)->count(),
                'certificates' => $this->earnedCertificates($user)->count(),
                'upcoming' => $upcoming->count(),
            ],
            'next' => $upcoming->first(),
            'upcoming' => $upcoming->slice(1, 3)->values(),
            'pendingCount' => $upcoming->filter->isPending()->count(),
            // Tickets voided by a cancelled event, with where the refund stands.
            'cancelledEvents' => $user->registrations()
                ->where('status', '!=', Registration::PENDING)
                ->whereHas('event', fn (Builder $q) => $q->where('status', 'cancelled')->where('ends_at', '>', now()->subDays(60)))
                ->with('event')
                ->get()
                ->filter(fn (Registration $r) => $r->isConfirmed() || $r->refund_status !== null)
                ->values(),
            'participation' => [
                'finished' => $finishedCount,
                'attended' => $attended,
                'missed' => $finishedCount - $attended,
                'rate' => $finishedCount > 0 ? (int) round($attended / $finishedCount * 100) : null,
                'cancelled' => $user->registrations()->where('status', Registration::CANCELLED)->count(),
            ],
            'notifications' => $notifications,
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    /** Valid entry passes only: the ones that get someone through the gate. */
    public function tickets(Request $request): View
    {
        return view('attendee.tickets', [
            'registrations' => $this->validTickets($request->user())
                ->with(['event' => fn ($q) => $q->with('chapter')->withCount(['publishedMaterials as materials_count'])])
                ->get()
                ->sortBy(fn (Registration $r) => $r->event->starts_at)
                ->values(),
            'pending' => $this->active($request->user())->where('status', Registration::PENDING)->count(),
        ]);
    }

    public function certificates(Request $request): View
    {
        return view('attendee.certificates', [
            'registrations' => $this->earnedCertificates($request->user())
                ->with(['event' => fn ($q) => $q->with('chapter')->withCount(['publishedMaterials as materials_count'])])
                ->get()
                ->sortByDesc(fn (Registration $r) => $r->event->ends_at)
                ->values(),
        ]);
    }

    /** Materials of every event the attendee holds a confirmed ticket for, grouped by event. */
    public function materials(Request $request): View
    {
        $eventIds = $this->confirmed($request->user())->pluck('event_id');

        return view('attendee.materials', [
            'groups' => Material::query()
                ->whereIn('event_id', $eventIds)
                ->where('status', Material::APPROVED)
                ->with('event:id,title,starts_at,ends_at,venue,city,status')
                ->latest()
                ->get()
                ->groupBy('event_id')
                ->sortByDesc(fn ($materials) => $materials->first()->event->starts_at),
        ]);
    }

    /** Registrations holding a seat, for events that were not cancelled. */
    private function active(User $user): HasMany
    {
        return $user->registrations()
            ->whereIn('status', Registration::HOLDS_SEAT)
            ->whereHas('event', fn (Builder $q) => $q->where('status', '!=', 'cancelled'));
    }

    private function confirmed(User $user): HasMany
    {
        return $user->registrations()
            ->where('status', Registration::CONFIRMED)
            ->whereHas('event', fn (Builder $q) => $q->where('status', '!=', 'cancelled'));
    }

    private function validTickets(User $user): HasMany
    {
        return $this->confirmed($user)->whereHas('event', fn (Builder $q) => $q->where('ends_at', '>', now()));
    }

    private function earnedCertificates(User $user): HasMany
    {
        return $this->confirmed($user)
            ->whereNotNull('checked_in_at')
            ->whereHas('event', fn (Builder $q) => $q->where('ends_at', '<=', now()));
    }
}
