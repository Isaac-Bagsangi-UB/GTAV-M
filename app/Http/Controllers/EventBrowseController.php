<?php

namespace App\Http\Controllers;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Public event discovery, open to guests. Every query starts from Event::visibleToPublic(), so drafts,
 * unpublished and archived events never appear in listings, counts, filters, search or pagination.
 */
class EventBrowseController extends Controller
{
    /** Time windows for the "When" filter: key => [label, days ahead]. "past" lists finished events instead. */
    public const WINDOWS = [
        'week' => ['Next 7 days', 7],
        'month' => ['Next 30 days', 30],
        'quarter' => ['Next 3 months', 90],
        'past' => ['Past events', 0],
    ];

    /**
     * The event feed: upcoming published events as ticket cards, with filters, counts per chapter and type,
     * and a note on each card about the visitor's own link to the event (their pass, their talk, their chapter).
     */
    public function index(Request $request): View|RedirectResponse
    {
        // Venue Gate Staff do not browse the catalog: they work from the events assigned to them.
        if ($request->user()?->hasRole(User::ROLE_GATE)) {
            return redirect()->route('gate.events');
        }
        // Guest speakers work from their assignments; open calls for speakers are listed on their events page.
        if ($request->user()?->hasRole(User::ROLE_SPEAKER)) {
            return redirect()->route('speaker.events');
        }

        $type = array_key_exists((string) $request->input('type'), Event::TYPES) ? $request->input('type') : null;
        $window = array_key_exists((string) $request->input('when'), self::WINDOWS) ? $request->input('when') : null;
        $onlyOpen = $request->boolean('open');

        $past = $window === 'past';

        $events = ($past ? $this->past() : $this->upcoming())
            ->when($request->filled('chapter'), fn ($q) => $q->where('chapter_id', $request->integer('chapter')))
            ->when($type, fn ($q) => $q->where('type', $type))
            ->when($window && ! $past, fn ($q) => $q->where('starts_at', '<=', now()->addDays(self::WINDOWS[$window][1])))
            ->when($onlyOpen, fn ($q) => $this->scopeOpenForRegistration($q))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->input('q').'%';
                $q->where(fn ($w) => $w->where('title', 'like', $term)->orWhere('city', 'like', $term)->orWhere('venue', 'like', $term));
            })
            ->with(['chapter', 'parent'])
            ->withCount(['confirmedRegistrations', 'pendingRegistrations'])
            ->orderBy('starts_at', $past ? 'desc' : 'asc')
            ->paginate(12)
            ->withQueryString();

        return view('events.index', [
            'events' => $events,
            'chapters' => Chapter::orderBy('name')->get(),
            'chapterCounts' => $this->upcoming()->selectRaw('chapter_id, count(*) as total')->groupBy('chapter_id')->pluck('total', 'chapter_id'),
            'typeCounts' => $this->upcoming()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type'),
            'upcomingCount' => $this->upcoming()->count(),
            'openCount' => $this->scopeOpenForRegistration($this->upcoming())->count(),
            'historyEnabled' => config('events.public_history_days') > 0,
            'activeType' => $type,
            'activeWindow' => $window,
            'onlyOpen' => $onlyOpen,
            'connections' => $this->connections($request->user(), $events->getCollection()),
            // The flagship event leads the first page of the unfiltered feed.
            'spotlight' => $events->onFirstPage() && ! $request->hasAny(['q', 'chapter', 'type', 'when', 'open']) ? Event::spotlight() : null,
        ]);
    }

    /** Public events that have not ended yet, including announced cancellations (shown with their notice). */
    private function upcoming(): Builder
    {
        return Event::visibleToPublic()->where('ends_at', '>=', now());
    }

    /** Finished public events, as far back as the public history setting allows (none when it is 0). */
    private function past(): Builder
    {
        $days = (int) config('events.public_history_days');

        return Event::visibleToPublic()
            ->where('ends_at', '<', now())
            ->where('ends_at', '>=', now()->subDays(max(0, $days)))
            ->when($days <= 0, fn ($q) => $q->whereRaw('1 = 0'));
    }

    /** Same rule as Event::registrationState() === 'open', in SQL: published, inside the registration window, not closed early, not started, with seats left. */
    private function scopeOpenForRegistration(Builder $query): Builder
    {
        return $query
            ->where('events.status', 'published')
            ->whereNull('registration_closed_at')
            ->where('starts_at', '>', now())
            ->where('registration_opens_at', '<=', now())
            ->where('registration_closes_at', '>=', now())
            ->whereRaw('capacity > (select count(*) from registrations where registrations.event_id = events.id and registrations.status in (?, ?))', Registration::HOLDS_SEAT);
    }

    /**
     * How the visitor is linked to each event on the page, for the ribbon on its card.
     *
     * @param  Collection<int, Event>  $events
     * @return array<int, string> event id => pass, speaking or manage
     */
    private function connections(?User $user, Collection $events): array
    {
        if (! $user || $events->isEmpty()) {
            return [];
        }

        $ids = $events->modelKeys();
        $connections = [];

        // Only a chapter manager's own chapter is marked: an administrator manages every event, so a ribbon on all of them would say nothing.
        if ($user->hasRole(User::ROLE_MANAGER)) {
            foreach ($events->where('chapter_id', $user->chapter_id) as $event) {
                $connections[$event->id] = 'manage';
            }
        }
        foreach ($user->sessions()->whereIn('events.id', $ids)->pluck('events.id') as $id) {
            $connections[$id] = 'speaking';
        }
        foreach ($user->registrations()->whereIn('event_id', $ids)->where('status', Registration::CONFIRMED)->pluck('event_id') as $id) {
            $connections[$id] = 'pass';
        }

        return $connections;
    }

    public function show(Request $request, Event $event): View
    {
        $user = $request->user();

        // Public events for everyone; drafts, unpublished and archived events only for the people linked to them.
        // Anyone else gets a plain 404, so the address does not even reveal that the event exists.
        abort_unless(Gate::forUser($user)->allows('view-event', $event), 404);
        // Gate staff work from their assigned events only; any other event page is not theirs to browse.
        abort_if($user?->hasRole(User::ROLE_GATE) && ! $event->staff()->whereKey($user->id)->exists(), 404);
        // A guest speaker opens the events they are linked to (invited, speaking or proposed) and events whose call for
        // speakers is open, so they can apply; no other event page is theirs to browse.
        abort_if($user?->hasRole(User::ROLE_SPEAKER) && ! $this->speakerMayOpen($user, $event), 404);

        $event->load([
            'chapter',
            'parent',
            'organizer:id,first_name,last_name,company,role',
            'speakers:id,first_name,last_name,company',
            'children' => fn ($q) => $q->visibleToPublic()->withCount(['confirmedRegistrations', 'pendingRegistrations']),
        ])->loadCount(['confirmedRegistrations', 'pendingRegistrations']);

        // The gate roster is operational information: only for the event's managers and the staff themselves.
        $canSeeStaff = $user && (Gate::forUser($user)->allows('manage-event', $event) || $event->staff()->whereKey($user->id)->exists());
        if ($canSeeStaff) {
            $event->load('staff:id,first_name,last_name,company,role');
        }

        $canAccessMaterials = $user && Gate::forUser($user)->allows('access-materials', $event);

        // A guest speaker sees where they stand with this event: invited, on the programme, or their proposal.
        $isSpeaker = $user?->hasRole(User::ROLE_SPEAKER) ?? false;

        return view('events.show', [
            'event' => $event,
            'speakerStatus' => $isSpeaker ? $event->speakerInvitations()->whereKey($user->id)->first()?->pivot->status : null,
            'proposal' => $isSpeaker ? $event->speakerProposals()->where('user_id', $user->id)->first() : null,
            'registration' => $user?->registrations()->where('event_id', $event->id)->first(),
            'canAccessMaterials' => $canAccessMaterials,
            'canSeeStaff' => $canSeeStaff,
            'materials' => $canAccessMaterials ? $event->publishedMaterials()->get() : collect(),
            'materialCount' => $event->publishedMaterials()->count(),
            'structuredData' => $this->structuredData($event),
        ]);
    }

    private function speakerMayOpen(User $speaker, Event $event): bool
    {
        // The expo around a workshop they speak at, and the workshops inside an expo they speak at, count as theirs too.
        $family = Event::query()
            ->whereKey(array_filter([$event->id, $event->parent_id]))
            ->orWhere('parent_id', $event->id)
            ->pluck('id');

        return $event->acceptsSpeakerProposals()
            || $speaker->speakerInvitations()->whereIn('events.id', $family)->wherePivot('status', '!=', Event::SPEAKER_DECLINED)->exists()
            || $event->speakerProposals()->where('user_id', $speaker->id)->exists();
    }

    /** Streams the event's venue photo from the private disk. Same visibility rule as the event page. */
    public function cover(Request $request, Event $event): StreamedResponse
    {
        $user = $request->user();

        abort_unless(Gate::forUser($user)->allows('view-event', $event), 404);
        abort_unless($event->cover_path && Storage::disk('local')->exists($event->cover_path), 404);

        return Storage::disk('local')->response($event->cover_path, null, [
            // The URL carries a version number, so browsers may keep the image for a week.
            'Cache-Control' => $event->isPublic() ? 'public, max-age=604800' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** schema.org description of the event, so search engines can show its date, place and price. */
    private function structuredData(Event $event): string
    {
        return json_encode(array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'BusinessEvent',
            'name' => $event->title,
            'description' => $event->description,
            'startDate' => $event->starts_at->toIso8601String(),
            'endDate' => $event->ends_at->toIso8601String(),
            'eventStatus' => $event->status === 'cancelled' ? 'https://schema.org/EventCancelled' : 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'location' => ['@type' => 'Place', 'name' => $event->venue, 'address' => $event->city ?: $event->venue],
            'image' => $event->coverUrl(),
            'organizer' => ['@type' => 'Organization', 'name' => 'Global Trade Association, '.$event->chapter->name, 'url' => url('/')],
            'offers' => [
                '@type' => 'Offer',
                'price' => number_format((float) $event->ticket_price, 2, '.', ''),
                'priceCurrency' => 'USD',
                'url' => route('events.show', $event),
                'availability' => match ($event->registrationState()) {
                    'open' => 'https://schema.org/InStock',
                    'not_open' => 'https://schema.org/PreSale',
                    'full' => 'https://schema.org/SoldOut',
                    default => 'https://schema.org/Discontinued', // registration closed or event over
                },
                'validFrom' => $event->registration_opens_at->toIso8601String(),
            ],
        ], fn ($value) => $value !== null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }
}
