<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class EventController extends Controller
{
    /**
     * GET /api/v1/events?chapter=&type=&q= : public, upcoming events (announced cancellations included, marked as such).
     * Drafts, unpublished and archived events never appear, whatever the filters.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $events = Event::visibleToPublic()
            ->where('ends_at', '>=', now())
            ->when($request->filled('chapter'), fn ($q) => $q->where('chapter_id', $request->integer('chapter')))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
            ->when($request->filled('q'), fn ($q) => $q->where('title', 'like', '%'.$request->input('q').'%'))
            ->with('chapter')
            ->withCount(['confirmedRegistrations', 'pendingRegistrations'])
            ->orderBy('starts_at')
            ->paginate(min(50, max(1, $request->integer('per_page', 15))));

        return EventResource::collection($events);
    }

    /**
     * GET /api/v1/events/{event} : same rule as the event page. A bearer token is optional; with one, the event's
     * managers and linked people can read events that are not public. Everyone else gets a 404.
     */
    public function show(Request $request, Event $event): EventResource
    {
        abort_unless(Gate::forUser($request->user('sanctum'))->allows('view-event', $event), 404);

        $event->load([
            'chapter',
            'children' => fn ($q) => $q->visibleToPublic()->withCount(['confirmedRegistrations', 'pendingRegistrations']),
        ])->loadCount(['confirmedRegistrations', 'pendingRegistrations']);

        return new EventResource($event);
    }
}
