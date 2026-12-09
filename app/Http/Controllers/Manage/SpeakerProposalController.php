<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\SpeakerProposal;
use App\Notifications\SpeakerProposalDecided;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** An event's call for speakers and the proposals sent to it, decided by the event's chapter managers or an administrator. */
class SpeakerProposalController extends Controller
{
    /** Opens the call for speakers (optionally until a closing date) or closes it. */
    public function updateCall(Request $request, Event $event): RedirectResponse
    {
        Gate::authorize('manage-event', $event);

        if ($event->isReadOnly()) {
            return back()->with('error', $event->readOnlyReason());
        }

        $data = $request->validate([
            'open' => ['required', 'boolean'],
            'close_at' => ['nullable', 'date', 'after:now', 'before:'.$event->starts_at->toDateTimeString()],
        ], [
            'close_at.before' => 'The call for speakers must close before the event starts.',
            'close_at.after' => 'Choose a closing date in the future.',
        ]);
        $open = (bool) $data['open'];

        if ($open && ($blocker = $event->chapter->newWorkBlocker())) {
            return back()->with('error', $blocker);
        }

        if ($open && $event->starts_at->isPast()) {
            return back()->with('error', 'This event has already started.');
        }

        $event->forceFill([
            'speaker_proposals_open' => $open,
            'speaker_proposals_close_at' => $open ? ($data['close_at'] ?? null) : $event->speaker_proposals_close_at,
        ])->save();

        AuditLog::record(
            $open ? 'event.speaker_call_opened' : 'event.speaker_call_closed',
            ($open ? 'Opened' : 'Closed').' the call for speakers for "'.$event->title.'"'.($open && $event->speaker_proposals_close_at ? ' until '.$event->speaker_proposals_close_at->format('M j, Y g:i A') : ''),
            subject: $event,
        );

        return back()->with('success', $open
            ? ($event->status === 'published' ? 'Call for speakers opened. Guest speakers can apply from the event page.' : 'Call for speakers opened. Speakers can apply once the event is published.')
            : 'Call for speakers closed. Proposals already sent can still be decided.');
    }

    /** Accepts a proposal (the speaker joins the programme with the proposed topic) or declines it with a note. */
    public function decide(Request $request, Event $event, SpeakerProposal $proposal): RedirectResponse
    {
        abort_unless($proposal->event_id === $event->id, 404);
        Gate::authorize('decide-speaker-proposal', $event);

        if ($event->isReadOnly()) {
            return back()->with('error', $event->readOnlyReason());
        }

        $data = $request->validateWithBag('decision', [
            'decision' => ['required', Rule::in(['accept', 'decline'])],
            'decision_note' => ['nullable', 'required_if:decision,decline', 'string', 'max:500'],
        ], [
            'decision_note.required_if' => 'Give the speaker a short reason when declining.',
        ]);
        $accept = $data['decision'] === 'accept';

        if ($accept && ($blocker = $event->speakerReplyBlocker() ?? $event->chapter->newWorkBlocker())) {
            return back()->with('error', $blocker);
        }

        if ($accept && ! $proposal->speaker->isActive()) {
            return back()->with('error', 'This speaker account is deactivated, so the proposal cannot be accepted.');
        }

        $decided = DB::transaction(function () use ($request, $event, $proposal, $accept, $data) {
            $locked = SpeakerProposal::whereKey($proposal->id)->lockForUpdate()->first();
            if (! $locked->isPending()) {
                return null;
            }

            $locked->forceFill([
                'status' => $accept ? SpeakerProposal::ACCEPTED : SpeakerProposal::DECLINED,
                'decision_note' => $data['decision_note'] ?? null,
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
            ])->save();

            // The speaker asked to speak, so accepting puts them straight on the programme: no second confirmation.
            if ($accept) {
                $event->speakerInvitations()->syncWithoutDetaching([$locked->user_id => [
                    'topic' => $locked->topic,
                    'status' => Event::SPEAKER_CONFIRMED,
                    'invited_by' => $request->user()->id,
                    'responded_at' => now(),
                    'response_note' => null,
                ]]);
            }

            AuditLog::record(
                $accept ? 'proposal.accepted' : 'proposal.declined',
                ($accept ? 'Accepted' : 'Declined').' the proposal "'.$locked->topic.'" from '.$locked->speaker->name.' for "'.$event->title.'"'.(! $accept ? '. Reason: '.$locked->decision_note : ''),
                subject: $event,
                old: ['status' => SpeakerProposal::PENDING],
                new: ['status' => $locked->status],
            );

            return $locked;
        });

        if (! $decided) {
            return back()->with('error', 'This proposal has already been decided or withdrawn.');
        }

        $decided->speaker->notify(new SpeakerProposalDecided($decided));

        return back()->with('success', $accept
            ? $decided->speaker->name.' is now on the programme.'
            : 'Proposal declined. '.$decided->speaker->name.' has been told.');
    }
}
