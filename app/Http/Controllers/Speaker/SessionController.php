<?php

namespace App\Http\Controllers\Speaker;

use App\Http\Controllers\Controller;
use App\Models\Event;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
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

    /** The speaker's sessions, upcoming first; a search box (event, city, venue or topic) narrows both groups. */
    public function index(Request $request): View
    {
        $show = array_key_exists((string) $request->query('show'), self::SHOWS) ? (string) $request->query('show') : 'upcoming';
        $search = trim((string) $request->query('q'));
        $needle = mb_strtolower($search);

        $sessions = $request->user()->sessions()
            ->with(['chapter', 'materials'])
            ->withCount('confirmedRegistrations')
            ->orderBy('starts_at')
            ->get()
            ->filter(fn (Event $e) => $needle === '' || str_contains(mb_strtolower(implode(' ', [
                $e->title, $e->venue, $e->city, $e->pivot->topic,
            ])), $needle))
            ->values();

        $groups = [
            'upcoming' => $sessions->filter(fn (Event $e) => $e->ends_at->isFuture())->values(),
            'past' => $sessions->filter(fn (Event $e) => $e->ends_at->isPast())->reverse()->values(),
        ];

        return view('speaker.sessions', [
            'groups' => $show === 'all' ? $groups : [$show => $groups[$show]],
            'counts' => array_map(fn ($group) => $group->count(), $groups) + ['all' => $sessions->count()],
            'show' => $show,
            'search' => $search,
        ]);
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
