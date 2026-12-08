<?php

namespace App\Http\Controllers\Gate;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\User;
use App\Services\CheckInService;
use App\Support\Recipients;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Gate Operations: the scanner-first workspace of Venue Gate Staff, on a phone, tablet or desktop.
 *
 * Staff only ever see events they are explicitly assigned to (event_staff). Every request is authorised again on the
 * server with the scan-event gate, so changing an event id in the address or a request never reaches another event.
 * Pages are sent with "no-store", so after logging out the Back button cannot show the gate screens again.
 */
class ScannerController extends Controller
{
    /** The scanner, for the selected assigned event. */
    public function index(Request $request, CheckInService $service): Response
    {
        $user = $request->user();
        $events = $this->assignedEvents($user);

        if ($request->filled('event')) {
            // An event that is not assigned to this person looks the same as one that does not exist.
            $event = $events->firstWhere('id', $request->integer('event'));
            abort_unless($event, 404);
        } else {
            $event = $events->first(fn (Event $e) => $e->admissionState() === 'open') ?? $events->first();
        }

        return $this->private(response()->view('gate.scanner', [
            'event' => $event,
            'eventCount' => $events->count(),
            'canScan' => $event && $event->admissionState() === 'open',
            'attendance' => $event ? $service->attendance($event) : null,
            'activity' => $event ? $service->recentActivity($event, 8, $user) : [],
            // Who to call at this event: its chapter's managers.
            'supervisors' => $event ? Recipients::chapterManagers($event->chapter_id)
                ->map(fn (User $manager) => ['name' => $manager->name, 'email' => $manager->email])->all() : [],
        ]));
    }

    /** The events this staff member is assigned to, with whether each one can be scanned now. */
    public function events(Request $request): Response
    {
        return $this->private(response()->view('gate.events', [
            'events' => $this->assignedEvents($request->user()),
        ]));
    }

    /** Live figures for the polling fallback when the WebSocket connection is not available. */
    public function attendance(Request $request, CheckInService $service): JsonResponse
    {
        $event = $this->authorizedEvent($request);

        return response()->json(['data' => $service->attendance($event)])->header('Cache-Control', 'no-store');
    }

    /** Find a ticket holder by name or ticket code when the QR code will not scan. */
    public function search(Request $request, CheckInService $service): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:64']]);
        $event = $this->authorizedEvent($request);

        return response()->json(['data' => $service->search($event, $data['q'])]);
    }

    public function scan(Request $request, CheckInService $service): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'device' => ['nullable', 'string', 'max:40', 'regex:/^[\pL\pN ._#-]+$/u'],
        ]);
        $event = $this->authorizedEvent($request);

        return response()->json($service->scan($data['code'], $event, $request->user(), $data['device'] ?? 'Web scanner'));
    }

    /**
     * Assigned events that are announced (published, or cancelled after publishing) and not long over.
     * Drafts, unpublished and archived events never appear, even when assigned.
     *
     * @return Collection<int, Event>
     */
    private function assignedEvents(User $user): Collection
    {
        return $user->gateAssignments()
            ->whereNull('events.archived_at')
            ->where(fn ($q) => $q->where('events.status', 'published')
                ->orWhere(fn ($c) => $c->where('events.status', 'cancelled')->whereNotNull('events.published_at')))
            ->where('ends_at', '>=', now()->subHours(12))
            ->orderBy('starts_at')
            ->take(50)
            ->get();
    }

    private function authorizedEvent(Request $request): Event
    {
        $data = $request->validate(['event_id' => ['required', 'integer']]);
        $event = Event::find($data['event_id']);
        // Unknown and unassigned events answer the same way.
        abort_unless($event && Gate::allows('scan-event', $event), 403, 'You are not assigned to this event.');

        return $event;
    }

    private function private(Response $response): Response
    {
        return $response->header('Cache-Control', 'no-store, private, max-age=0');
    }
}
