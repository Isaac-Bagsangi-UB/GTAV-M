<?php

namespace App\Http\Controllers\Speaker;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Material;
use App\Models\SpeakerAssignment;
use App\Models\User;
use App\Support\Recipients;
use App\Support\SignalPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * The Guest Speaker portal: the dashboard, assigned events, sessions, one session's page, materials and certificates.
 *
 * Everything is read through the signed-in speaker's own assignments ($request->user()->speakerInvitations()), so a
 * speaker never sees another speaker's records or an event they are not linked to. Rules shared by every page:
 *  - an assignment counts once the speaker accepted it (status "confirmed");
 *  - a cancelled event's assignment is kept for the record but never counts as an active engagement;
 *  - a certificate exists only for a confirmed assignment at an event that took place (ended, not cancelled).
 */
class PortalController extends Controller
{
    /** Rows per page on the portal lists (events, sessions, certificates) and the shared-files panel. */
    public const PER_PAGE = 10;

    /** @var array<string, string> */
    public const EVENT_FILTERS = [
        'upcoming' => 'Upcoming',
        'ongoing' => 'Ongoing',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    public function dashboard(Request $request): View
    {
        $user = $request->user();
        $confirmed = $this->confirmed($user);
        $active = $confirmed->filter(fn (Event $e) => $this->stateOf($e) === 'upcoming' || $this->stateOf($e) === 'ongoing')->values();
        $materials = $user->materialsUploaded()->with('event')->latest('updated_at')->get();
        $next = $active->first();

        return view('speaker.dashboard', [
            'user' => $user,
            'counts' => [
                'assigned' => $confirmed->filter(fn (Event $e) => $e->status !== 'cancelled')->count(),
                'sessions' => $active->count(),
                'materials' => $materials->count(),
                'certificates' => $this->eligibleCertificates($confirmed)->count(),
            ],
            'pendingReview' => $materials->where('status', Material::PENDING)->count(),
            'changesRequested' => $materials->where('status', Material::REJECTED)->values(),
            'next' => $next,
            'nextMaterials' => $next ? $materials->where('event_id', $next->id)->values() : collect(),
            'organisers' => $next ? Recipients::chapterManagers($next->chapter_id) : collect(),
            'later' => $active->slice(1, 3)->values(),
            'recentMaterials' => $materials->take(3),
            'certificates' => $this->eligibleCertificates($confirmed)->sortByDesc('ends_at')->take(2)->values(),
            'invitations' => $this->openInvitations($user),
            'dueSoon' => $active->filter(fn (Event $e) => $e->pivot->materials_due_at?->between(now(), now()->addDays(7))
                && $materials->where('event_id', $e->id)->isEmpty())->values(),
            'notifications' => $user->notifications()->limit(5)->get()->map(fn (DatabaseNotification $n) => SignalPresenter::present($n)),
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    public function events(Request $request): View
    {
        $user = $request->user();
        $confirmed = $this->confirmed($user);
        $grouped = $confirmed->groupBy(fn (Event $e) => $this->stateOf($e));
        $show = array_key_exists((string) $request->query('show'), self::EVENT_FILTERS) ? (string) $request->query('show') : 'upcoming';
        $materials = $user->materialsUploaded()->get()->groupBy('event_id');

        $events = ($grouped[$show] ?? collect())->values();
        if (in_array($show, ['completed', 'cancelled'], true)) {
            $events = $events->sortByDesc('starts_at')->values();
        }
        $events = $this->paginate($events, $request);

        $linkedIds = $user->speakerInvitations()->pluck('events.id')->merge($user->speakerProposals()->pluck('event_id'));

        return view('speaker.events', [
            'show' => $show,
            'counts' => collect(self::EVENT_FILTERS)->map(fn ($label, $key) => ($grouped[$key] ?? collect())->count())->all(),
            'events' => $events,
            'materials' => $materials,
            'invitations' => $this->openInvitations($user),
            'proposals' => $user->speakerProposals()->with('event')->latest('updated_at')->get(),
            // Events taking speaker proposals that this speaker is not linked to yet: the only events they can discover.
            'openCalls' => Event::published()
                ->whereNull('archived_at')
                ->where('speaker_proposals_open', true)
                ->where('starts_at', '>', now())
                ->where(fn (Builder $q) => $q->whereNull('speaker_proposals_close_at')->orWhere('speaker_proposals_close_at', '>', now()))
                ->whereNotIn('id', $linkedIds)
                ->with('chapter')
                ->orderBy('starts_at')
                ->limit(12)
                ->get(),
        ]);
    }

    public function sessions(Request $request): View
    {
        $user = $request->user();
        $show = in_array($request->query('show'), ['upcoming', 'past', 'all'], true) ? (string) $request->query('show') : 'upcoming';
        $confirmed = $this->confirmed($user)->filter(fn (Event $e) => $e->status !== 'cancelled');

        $sessions = match ($show) {
            'upcoming' => $confirmed->filter(fn (Event $e) => $e->ends_at->isFuture()),
            'past' => $confirmed->filter(fn (Event $e) => $e->ends_at->isPast())->sortByDesc(fn (Event $e) => $this->sessionStart($e)),
            default => $confirmed,
        };

        return view('speaker.sessions', [
            'show' => $show,
            'sessions' => $this->paginate($sessions->values(), $request),
            'counts' => [
                'upcoming' => $confirmed->filter(fn (Event $e) => $e->ends_at->isFuture())->count(),
                'past' => $confirmed->filter(fn (Event $e) => $e->ends_at->isPast())->count(),
                'all' => $confirmed->count(),
            ],
            'materials' => $user->materialsUploaded()->get()->groupBy('event_id'),
        ]);
    }

    /** One session: its details, the organisers' instructions, the speaker's own files and the upload form. */
    public function session(Request $request, Event $event): View
    {
        $user = $request->user();

        /** @var SpeakerAssignment|null $assignment */
        $assignment = $event->speakerInvitations()->whereKey($user->id)->first()?->pivot;
        // Only the speaker's own invitation or assignment opens this page; anything else is simply not found.
        abort_if($assignment === null || $assignment->status === Event::SPEAKER_DECLINED, 404);

        $event->load(['chapter', 'parent:id,title'])->loadCount('confirmedRegistrations');

        return view('speaker.session', [
            'event' => $event,
            'assignment' => $assignment,
            'state' => $this->stateOf($event),
            'myMaterials' => $event->materials()->where('uploaded_by', $user->id)->get(),
            // Files from the organisers and other speakers that are published for this event.
            'resources' => $assignment->isConfirmed()
                ? $event->publishedMaterials()->where('uploaded_by', '!=', $user->id)->with('uploader:id,first_name,last_name,role')->get()
                : collect(),
            'uploadBlocker' => $event->speakerMaterialsBlocker($assignment),
            'organisers' => Recipients::chapterManagers($event->chapter_id),
            'certificateReady' => $this->isCertificateEligible($event, $assignment),
        ]);
    }

    public function materials(Request $request): View
    {
        $user = $request->user();
        $confirmed = $this->confirmed($user);
        // Where the speaker can upload right now (confirmed, event on, deadline not passed), soonest session first.
        $uploadTargets = $confirmed->filter(fn (Event $e) => $e->speakerMaterialsBlocker($e->pivot) === null)->values();

        return view('speaker.materials', [
            'submissions' => $user->materialsUploaded()->with('event.parent:id,title')->latest('updated_at')->get(),
            'uploadTargets' => $uploadTargets,
            // Only real deadlines are listed; a session without one takes files until its event ends.
            'deadlines' => $uploadTargets->filter(fn (Event $e) => $e->pivot->materials_due_at !== null)
                ->sortBy(fn (Event $e) => $e->pivot->materials_due_at)
                ->take(5)
                ->values(),
            'assignments' => $confirmed->keyBy('id'),
            'resources' => Material::query()
                ->whereIn('event_id', $confirmed->filter(fn (Event $e) => $e->status !== 'cancelled')->pluck('id'))
                ->where('status', Material::APPROVED)
                ->where('uploaded_by', '!=', $user->id)
                ->with(['event:id,title,starts_at', 'uploader:id,first_name,last_name,role'])
                ->latest()
                ->limit(self::PER_PAGE)
                ->get(),
        ]);
    }

    public function certificates(Request $request): View
    {
        return view('speaker.certificates', [
            'certificates' => $this->paginate($this->eligibleCertificates($this->confirmed($request->user()))->sortByDesc('ends_at')->values(), $request),
            'upcomingCount' => $this->confirmed($request->user())->filter(fn (Event $e) => $e->status !== 'cancelled' && $e->ends_at->isFuture())->count(),
        ]);
    }

    /**
     * The speaker's confirmed assignments, cancelled ones included (kept for the record), soonest session first.
     *
     * @return Collection<int, Event>
     */
    private function confirmed(User $user): Collection
    {
        return $user->sessions()->with(['chapter', 'parent:id,title'])->get()
            ->sortBy(fn (Event $e) => $this->sessionStart($e))
            ->values();
    }

    /** @return Collection<int, Event> */
    private function openInvitations(User $user): Collection
    {
        return $user->speakerInvitations()
            ->wherePivot('status', Event::SPEAKER_INVITED)
            ->where('ends_at', '>', now())
            ->where('events.status', '!=', 'cancelled')
            ->with(['chapter', 'parent:id,title'])
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * @param  Collection<int, Event>  $confirmed
     * @return Collection<int, Event>
     */
    private function eligibleCertificates(Collection $confirmed): Collection
    {
        return $confirmed->filter(fn (Event $e) => $this->isCertificateEligible($e, $e->pivot))->values();
    }

    private function isCertificateEligible(Event $event, SpeakerAssignment $assignment): bool
    {
        return $assignment->isConfirmed() && $event->status !== 'cancelled' && $event->ends_at->isPast();
    }

    /**
     * One page of an already sorted list, keeping the current filter in the page links.
     *
     * @param  Collection<int, Event>  $items
     * @return LengthAwarePaginator<int, Event>
     */
    private function paginate(Collection $items, Request $request): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage();

        return (new LengthAwarePaginator($items->forPage($page, self::PER_PAGE)->values(), $items->count(), self::PER_PAGE, $page, [
            'path' => $request->url(),
        ]))->withQueryString();
    }

    /** Where an assignment stands, for the filters: cancelled, completed, ongoing or upcoming. */
    private function stateOf(Event $event): string
    {
        return match (true) {
            $event->status === 'cancelled' => 'cancelled',
            $event->ends_at->isPast() => 'completed',
            $event->starts_at->isPast() => 'ongoing',
            default => 'upcoming',
        };
    }

    private function sessionStart(Event $event): \DateTimeInterface
    {
        return $event->pivot->session_starts_at ?? $event->starts_at;
    }
}
