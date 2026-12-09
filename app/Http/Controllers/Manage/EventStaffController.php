<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\User;
use App\Notifications\GateAssignmentChanged;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Assigns gate staff to an event. Staff can scan tickets only at the events they are assigned to,
 * so this is how a chapter decides who works which door.
 */
class EventStaffController extends Controller
{
    public function store(Request $request, Event $event): RedirectResponse
    {
        Gate::authorize('manage-event', $event);

        if ($event->isReadOnly()) {
            return back()->with('error', $event->readOnlyReason());
        }

        if ($blocker = $event->chapter->newWorkBlocker()) {
            return back()->with('error', $blocker);
        }

        // Only active gate staff of the event's own chapter can be assigned.
        $data = $request->validate([
            'staff_id' => ['required', Rule::exists('users', 'id')->where(fn ($q) => $q
                ->where('role', User::ROLE_GATE)
                ->where('chapter_id', $event->chapter_id)
                ->where(fn ($q) => User::constrainToActive($q)))],
        ], [
            'staff_id.exists' => 'Choose an active gate staff member of this event\'s chapter.',
        ]);

        $event->staff()->syncWithoutDetaching([$data['staff_id'] => ['assigned_by' => $request->user()->id]]);
        $member = User::find($data['staff_id']);
        AuditLog::record('event.staff_assigned', 'Assigned gate staff '.$member->name.' to "'.$event->title.'"', subject: $event, new: ['staff' => $member->name]);

        $member->notify(new GateAssignmentChanged($event, assigned: true));

        return back()->with('success', $member->name.' can now scan tickets for this event.');
    }

    public function destroy(Event $event, User $user): RedirectResponse
    {
        Gate::authorize('manage-event', $event);

        if ($event->isReadOnly()) {
            return back()->with('error', $event->readOnlyReason());
        }

        $event->staff()->detach($user->id);
        AuditLog::record('event.staff_removed', 'Removed gate staff '.$user->name.' from "'.$event->title.'"', subject: $event, old: ['staff' => $user->name]);

        $user->notify(new GateAssignmentChanged($event, assigned: false));

        return back()->with('success', $user->name.' can no longer scan tickets for this event.');
    }
}
