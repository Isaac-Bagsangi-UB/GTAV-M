<?php

namespace App\Http\Controllers\Speaker;

use App\Http\Controllers\Controller;
use App\Models\Event;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class SessionController extends Controller
{
    /**
     * The groups of sessions a speaker can switch between, with their labels.
     *
     * @var array<string, string>
     */
    public const SHOWS = [
        'upcoming' => 'Upcoming',
        'past' => 'Past',
        'all' => 'All',
    ];

    /**
     * The speaker's sessions, upcoming first, laid out as a dashboard: a welcome banner with the counts, the next
     * session featured, the rest as cards, and the coming schedule beside them. Type and region pills and a search box
     * (event, city, venue or topic) narrow the cards; the pills only offer the types and regions the speaker has.
     */
    public function index(Request $request): View
    {
        $show = array_key_exists((string) $request->query('show'), self::SHOWS) ? (string) $request->query('show') : 'upcoming';
        $search = trim((string) $request->query('q'));
        $needle = mb_strtolower($search);

        $all = $request->user()->sessions()
            ->with(['chapter', 'materials'])
            ->withCount(['confirmedRegistrations', 'pendingRegistrations'])
            ->orderBy('starts_at')
            ->get();

        $types = $all->pluck('type')->unique()->sort()->mapWithKeys(fn (string $type) => [$type => Event::TYPES[$type] ?? ucfirst($type)])->all();
        $regions = $all->pluck('chapter')->unique('id')->sortBy('name')->mapWithKeys(fn ($chapter) => [strtolower($chapter->code) => $chapter->name])->all();
        $type = array_key_exists((string) $request->query('type'), $types) ? (string) $request->query('type') : null;
        $region = array_key_exists((string) $request->query('region'), $regions) ? (string) $request->query('region') : null;

        $sessions = $all
            ->filter(fn (Event $e) => $type === null || $e->type === $type)
            ->filter(fn (Event $e) => $region === null || strtolower($e->chapter->code) === $region)
            ->filter(fn (Event $e) => $needle === '' || str_contains(mb_strtolower(implode(' ', [
                $e->title, $e->venue, $e->city, $e->pivot->topic,
            ])), $needle))
            ->values();

        $groups = [
            'upcoming' => $sessions->filter(fn (Event $e) => $e->ends_at->isFuture())->values(),
            'past' => $sessions->filter(fn (Event $e) => $e->ends_at->isPast())->reverse()->values(),
        ];

        // The next session gets the wide banner, so it is not repeated among the cards.
        $featured = $show !== 'past' ? $groups['upcoming']->first() : null;
        if ($featured) {
            $groups['upcoming'] = $groups['upcoming']->slice(1)->values();
        }

        return view('speaker.sessions', [
            'groups' => $show === 'all' ? $groups : [$show => $groups[$show]],
            'featured' => $featured,
            'counts' => [
                'upcoming' => $groups['upcoming']->count() + ($featured ? 1 : 0),
                'past' => $groups['past']->count(),
                'all' => $sessions->count(),
            ],
            'details' => $this->tileDetails($sessions),
            'schedule' => $all->filter(fn (Event $e) => $e->ends_at->isFuture())->take(5)->values(),
            'next' => $all->first(fn (Event $e) => $e->ends_at->isFuture()),
            'types' => $types,
            'regions' => $regions,
            'filters' => ['show' => $show, 'type' => $type, 'region' => $region, 'q' => $search],
        ]);
    }

    /**
     * One short, true line under each count tile, worked out from the sessions the filters leave.
     *
     * @param  Collection<int, Event>  $sessions
     * @return array{all: string, upcoming: string, past: string}
     */
    private function tileDetails(Collection $sessions): array
    {
        $upcoming = $sessions->filter(fn (Event $e) => $e->ends_at->isFuture());
        $live = $upcoming->filter(fn (Event $e) => $e->starts_at->isPast())->count();
        $next = $upcoming->first(fn (Event $e) => $e->starts_at->isFuture());
        $past = $sessions->filter(fn (Event $e) => $e->ends_at->isPast());
        $regions = $sessions->pluck('chapter_id')->unique()->count();

        return [
            'all' => $sessions->isEmpty() ? 'None yet' : 'Across '.$regions.' '.Str::plural('region', $regions),
            'upcoming' => match (true) {
                $live > 0 => $live.' happening now',
                $next !== null => 'Next on '.$next->starts_at->format('M j'),
                default => 'Nothing scheduled',
            },
            'past' => $past->isEmpty() ? 'No certificates yet' : $past->count().' '.Str::plural('certificate', $past->count()).' ready',
        ];
    }

    /** PDF certificate for a speaker, available once their session is over. */
    public function certificate(Request $request, Event $event): Response
    {
        $session = $request->user()->sessions()->with('chapter')->whereKey($event->id)->firstOrFail();

        abort_unless($session->ends_at->isPast(), 403, 'Speaker certificates are available after the event ends.');

        return Pdf::loadView('pdf.certificate', [
            'heading' => 'Certificate of Appreciation',
            'person' => $request->user(),
            'event' => $session,
            'lead' => 'served as guest speaker at the '.strtolower($session->typeLabel()),
            'topic' => $session->pivot->topic,
            'number' => 'SPK-'.$session->id.'-'.$request->user()->id,
            'note' => 'Issued to the assigned speaker of this event',
        ])->setPaper('a4', 'landscape')->download('speaker-certificate-'.$session->id.'.pdf');
    }
}
