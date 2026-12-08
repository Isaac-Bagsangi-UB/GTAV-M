<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\EventLifecycle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Moves an event through its lifecycle: publish, unpublish, close or reopen registration, cancel, archive.
 * EventLifecycle decides whether the action is allowed for this user at the event's current stage.
 */
class EventLifecycleController extends Controller
{
    /** Success messages, by action. */
    private const DONE = [
        'publish' => 'Event published. Attendees can see it now.',
        'unpublish' => 'Event unpublished. It is hidden from attendees; existing tickets are kept.',
        'close_registration' => 'Registration closed. Existing tickets are kept.',
        'reopen_registration' => 'Registration reopened.',
        'cancel' => 'Event cancelled. Ticket holders, speakers and gate staff have been notified.',
        'archive' => 'Event archived. It is read-only and kept for reporting.',
    ];

    public function __invoke(Request $request, Event $event, string $action, EventLifecycle $lifecycle): RedirectResponse
    {
        Gate::authorize('manage-event', $event);

        $user = $request->user();

        if ($reason = $lifecycle->blocker($action, $event, $user)) {
            return back()->with('error', $reason);
        }

        match ($action) {
            'publish' => $lifecycle->publish($event, $user),
            'unpublish' => $lifecycle->unpublish($event, $user),
            'close_registration' => $lifecycle->closeRegistration($event, $user),
            'reopen_registration' => $lifecycle->reopenRegistration($event, $user),
            'cancel' => $lifecycle->cancel($event, $user, $request->validate([
                'cancellation_reason' => ['required', 'string', 'min:10', 'max:1000'],
            ], [
                'cancellation_reason.required' => 'Give a reason. It is sent to everyone affected and kept in the audit log.',
                'cancellation_reason.min' => 'Give a reason of at least 10 characters. It is sent to everyone affected.',
            ])['cancellation_reason']),
            'archive' => $lifecycle->archive($event, $user),
        };

        return redirect()->route('manage.events.show', $event)->with('success', self::DONE[$action]);
    }
}
