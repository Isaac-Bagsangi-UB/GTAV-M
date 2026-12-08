<?php

namespace App\Http\Controllers;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Public catalog of published events. */
class EventBrowseController extends Controller
{
    /** Time windows for the "When" filter: key => [label, days ahead]. */
    public const WINDOWS = [
        'week' => ['Next 7 days', 7],
        'month' => ['Next 30 days', 30],
        'quarter' => ['Next 3 months', 90],
    ];

    /**
     * The event feed: upcoming published events as ticket cards, with filters, counts per chapter and type,
     * and a note on each card about the visitor's own link to the event (their pass, their talk, their chapter).
     */
    public function index(Request $request): View
    {
        $type = array_key_exists((string) $request->input('type'), Event::TYPES) ? $request->input('type') : null;
        $window = array_key_exists((string) $request->input('when'), self::WINDOWS) ? $request->input('when') : null;
        $onlyOpen = $request->boolean('open');

        $events = $this->upcoming()
            ->when($request->filled('chapter'), fn ($q) => $q->where('chapter_id', $request->integer('chapter')))
            ->when($type, fn ($q) => $q->where('type', $type))
            ->when($window, fn ($q) => $q->where('starts_at', '<=', now()->addDays(self::WINDOWS[$window][1])))
            ->when($onlyOpen, fn ($q) => $this->scopeOpenForRegistration($q))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->input('q').'%';
                $q->where(fn ($w) => $w->where('title', 'like', $term)->orWhere('city', 'like', $term)->orWhere('venue', 'like', $term));
            })
            ->with(['chapter', 'parent'])
            ->withCount('confirmedRegistrations')
            ->orderBy('starts_at')
            ->paginate(12)
            ->withQueryString();

        return view('events.index', [
            'events' => $events,
            'chapters' => Chapter::orderBy('name')->get(),
            'chapterCounts' => $this->upcoming()->selectRaw('chapter_id, count(*) as total')->groupBy('chapter_id')->pluck('total', 'chapter_id'),
            'typeCounts' => $this->upcoming()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type'),
            'upcomingCount' => $this->upcoming()->count(),
            'openCount' => $this->scopeOpenForRegistration($this->upcoming())->count(),
            'activeType' => $type,
            'activeWindow' => $window,
            'onlyOpen' => $onlyOpen,
            'connections' => $this->connections($request->user(), $events->getCollection()),
            // The flagship event leads the first page of the unfiltered feed.
            'spotlight' => $events->onFirstPage() && ! $request->hasAny(['q', 'chapter', 'type', 'when', 'open']) ? Event::spotlight() : null,
        ]);
    }

    /** Published events that have not ended yet. */
    private function upcoming(): Builder
    {
        return Event::published()->where('ends_at', '>=', now());
    }

    /** Same rule as Event::registrationState() === 'open', in SQL: inside the registration window with seats left. */
    private function scopeOpenForRegistration(Builder $query): Builder
    {
        return $query
            ->where('registration_opens_at', '<=', now())
            ->where('registration_closes_at', '>=', now())
            ->whereRaw('capacity > (select count(*) from registrations where registrations.event_id = events.id and registrations.status = ?)', [Registration::CONFIRMED]);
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

        // Drafts, unpublished and cancelled events are visible to the people who manage them, and to anyone who holds
        // a ticket for them, so ticket holders can still read what happened.
        abort_unless($this->isVisibleTo($event, $user), 404);

        $event->load([
            'chapter',
            'parent',
            'organizer:id,first_name,last_name,company,role',
            'speakers:id,first_name,last_name,company',
            'staff:id,first_name,last_name,company,role',
            'children' => fn ($q) => $q->where('status', 'published')->withCount('confirmedRegistrations'),
        ])->loadCount('confirmedRegistrations');

        $canAccessMaterials = $user && Gate::forUser($user)->allows('access-materials', $event);

        return view('events.show', [
            'event' => $event,
            'registration' => $user?->registrations()->where('event_id', $event->id)->first(),
            'canAccessMaterials' => $canAccessMaterials,
            'materials' => $canAccessMaterials ? $event->materials()->get() : collect(),
            'materialCount' => $event->materials()->count(),
            'structuredData' => $this->structuredData($event),
        ]);
    }

    /** Streams the event's venue photo from the private disk. Same visibility rule as the event page. */
    public function cover(Request $request, Event $event): StreamedResponse
    {
        $user = $request->user();

        abort_unless($this->isVisibleTo($event, $user), 404);
        abort_unless($event->cover_path && Storage::disk('local')->exists($event->cover_path), 404);

        return Storage::disk('local')->response($event->cover_path, null, [
            // The URL carries a version number, so browsers may keep the image for a week.
            'Cache-Control' => $event->status === 'published' ? 'public, max-age=604800' : 'private, no-store',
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

    /** Published events are public; any other event only for its managers and its ticket holders. */
    private function isVisibleTo(Event $event, ?User $user): bool
    {
        if ($event->status === 'published') {
            return true;
        }

        return $user !== null && (
            Gate::forUser($user)->allows('manage-event', $event)
            || $event->registrations()->where('user_id', $user->id)->exists()
        );
    }
}
