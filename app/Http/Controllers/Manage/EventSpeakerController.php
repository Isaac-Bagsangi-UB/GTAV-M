<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\SpeakerAssignment;
use App\Models\User;
use App\Notifications\SpeakerInvited;
use App\Notifications\SpeakerRemoved;
use App\Notifications\SpeakerSessionChanged;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * An event's speakers, as its chapter managers handle them. A manager invites a guest speaker, who then accepts or
 * declines; only speakers who accepted appear on the programme. Removing a speaker also withdraws an open invitation.
 */
class EventSpeakerController extends Controller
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

        if ($blocker = $event->speakerReplyBlocker()) {
            return back()->with('error', $blocker.' Speakers can no longer be invited.');
        }

        $data = $request->validate([
            'user_id' => ['required', Rule::exists('users', 'id')->where('role', User::ROLE_SPEAKER)->where(fn ($q) => User::constrainToActive($q))],
            'topic' => ['nullable', 'string', 'max:160'],
        ]);
        $speaker = User::findOrFail($data['user_id']);
        $topic = $data['topic'] ?? null;
        $current = $event->speakerInvitations()->whereKey($speaker->id)->first()?->pivot;

        // Someone already on the programme, or already invited, keeps their place: only the topic changes.
        if ($current && $current->status !== Event::SPEAKER_DECLINED) {
            $event->speakerInvitations()->updateExistingPivot($speaker->id, ['topic' => $topic ?? $current->topic]);

            return back()->with('success', $current->status === Event::SPEAKER_CONFIRMED
                ? $speaker->name.' is already speaking at this event. Topic updated.'
                : $speaker->name.' already has an invitation waiting. Topic updated.');
        }

        $event->speakerInvitations()->syncWithoutDetaching([$speaker->id => [
            'topic' => $topic,
            'status' => Event::SPEAKER_INVITED,
            'invited_by' => $request->user()->id,
            'responded_at' => null,
            'response_note' => null,
        ]]);
        AuditLog::record('event.speaker_invited', 'Invited speaker '.$speaker->name.' to "'.$event->title.'"', subject: $event, new: ['speaker' => $speaker->name, 'topic' => $topic]);

        $speaker->notify(new SpeakerInvited($event, $topic));

        return back()->with('success', 'Invitation sent. '.$speaker->name.' appears on the programme once they accept.');
    }

    /**
     * The organisers set up a speaker's session: topic, time slot within the event, room, instructions and the
     * deadline for materials. A confirmed speaker is told what changed.
     */
    public function update(Request $request, Event $event, User $user): RedirectResponse
    {
        Gate::authorize('manage-event', $event);

        if ($event->isReadOnly()) {
            return back()->with('error', $event->readOnlyReason());
        }

        /** @var SpeakerAssignment|null $assignment */
        $assignment = $event->speakerInvitations()->whereKey($user->id)->first()?->pivot;
        abort_if($assignment === null || $assignment->status === Event::SPEAKER_DECLINED, 404);

        $window = ['after_or_equal:'.$event->starts_at->toDateTimeString(), 'before_or_equal:'.$event->ends_at->toDateTimeString()];
        $data = $request->validateWithBag('session'.$user->id, [
            'topic' => ['nullable', 'string', 'max:160'],
            'session_starts_at' => ['nullable', 'date', ...$window],
            'session_ends_at' => ['nullable', 'required_with:session_starts_at', 'date', 'after:session_starts_at', ...$window],
            'room' => ['nullable', 'string', 'max:120'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'materials_due_at' => ['nullable', 'date', 'before_or_equal:'.$event->ends_at->toDateTimeString()],
        ], [
            'session_starts_at.after_or_equal' => 'The session must fall within the event ('.$event->dateRange().').',
            'session_starts_at.before_or_equal' => 'The session must fall within the event ('.$event->dateRange().').',
            'session_ends_at.before_or_equal' => 'The session must end before the event ends.',
            'session_ends_at.after_or_equal' => 'The session must fall within the event.',
            'materials_due_at.before_or_equal' => 'The materials deadline must be before the event ends.',
        ]);

        $before = $this->sessionSummary($assignment);
        $values = [
            'topic' => $data['topic'] ?? null,
            'session_starts_at' => $data['session_starts_at'] ?? null,
            'session_ends_at' => $data['session_ends_at'] ?? null,
            'room' => $data['room'] ?? null,
            'instructions' => $data['instructions'] ?? null,
            'materials_due_at' => $data['materials_due_at'] ?? null,
        ];
        $assignment->fill($values);
        if ($assignment->isDirty('materials_due_at')) {
            $values['materials_reminded_at'] = null;
        }
        $event->speakerInvitations()->updateExistingPivot($user->id, $values);

        $after = $this->sessionSummary($assignment);
        $changes = [];
        foreach ($after as $label => $value) {
            if ($value !== $before[$label]) {
                $changes[$label] = ['from' => $before[$label], 'to' => $value];
            }
        }

        if ($changes === []) {
            return back()->with('success', 'Nothing changed.');
        }

        AuditLog::record('event.speaker_session_updated', 'Updated the session of '.$user->name.' at "'.$event->title.'": changed '.implode(', ', array_map('strtolower', array_keys($changes))), subject: $event, old: array_map(fn ($c) => $c['from'], $changes), new: array_map(fn ($c) => $c['to'], $changes));

        if ($assignment->isConfirmed() && $user->isActive()) {
            $user->notify(new SpeakerSessionChanged($event, $changes));
        }

        return back()->with('success', 'Session details saved.'.($assignment->isConfirmed() ? ' '.$user->name.' has been told what changed.' : ''));
    }

    public function destroy(Event $event, User $user): RedirectResponse
    {
        Gate::authorize('manage-event', $event);

        if ($event->isReadOnly()) {
            return back()->with('error', $event->readOnlyReason());
        }

        $status = $event->speakerInvitations()->whereKey($user->id)->first()?->pivot->status;
        abort_if($status === null, 404);

        $event->speakerInvitations()->detach($user->id);
        AuditLog::record('event.speaker_removed', 'Removed speaker '.$user->name.' from "'.$event->title.'"', subject: $event, old: ['speaker' => $user->name, 'status' => $status]);
        $user->notify(new SpeakerRemoved($event, wasInvitation: $status === Event::SPEAKER_INVITED));

        return back()->with('success', $status === Event::SPEAKER_INVITED ? 'Invitation withdrawn.' : 'Speaker removed from this event.');
    }

    /**
     * Readable session details, keyed by label, for comparing before and after a change.
     *
     * @return array<string, string>
     */
    private function sessionSummary(SpeakerAssignment $assignment): array
    {
        $time = fn ($value) => $value ? Carbon::parse($value)->format('M j, Y g:i A') : 'not set';

        return [
            'Topic' => $assignment->topic ?: 'not set',
            'Session start' => $time($assignment->session_starts_at),
            'Session end' => $time($assignment->session_ends_at),
            'Room' => $assignment->room ?: 'not set',
            'Materials deadline' => $time($assignment->materials_due_at),
            'Instructions' => $assignment->instructions ? 'updated' : 'none',
        ];
    }
}
