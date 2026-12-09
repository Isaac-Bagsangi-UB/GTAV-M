<?php

namespace App\Http\Controllers\Speaker;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\SpeakerProposal;
use App\Notifications\SpeakerProposalReceived;
use App\Support\Recipients;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/** A guest speaker's proposals to speak at events that have a call for speakers open. */
class ProposalController extends Controller
{
    /**
     * One proposal per speaker and event. A withdrawn proposal can be sent again; a decided one cannot.
     */
    public function store(Request $request, Event $event): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Gate::allows('propose-session', $event), 404);

        if ($blocker = $event->speakerProposalBlocker() ?? $event->chapter->newWorkBlocker()) {
            return back()->with('error', $blocker);
        }

        if ($event->speakerInvitations()->whereKey($user->id)->wherePivot('status', '!=', Event::SPEAKER_DECLINED)->exists()) {
            return back()->with('error', 'You are already invited to this event, so there is no need to send a proposal.');
        }

        $data = $request->validateWithBag('proposal', [
            'topic' => ['required', 'string', 'max:160'],
            'summary' => ['required', 'string', 'min:30', 'max:2000'],
            'experience' => ['nullable', 'string', 'max:1000'],
            'link' => ['nullable', 'url:https,http', 'max:255'],
        ], [
            'summary.min' => 'Tell the organisers a little more about the session: at least 30 characters.',
        ]);

        $existing = SpeakerProposal::where('event_id', $event->id)->where('user_id', $user->id)->first();
        if ($existing && $existing->status !== SpeakerProposal::WITHDRAWN) {
            return back()->with('error', 'You have already sent a proposal for this event.');
        }

        try {
            $proposal = DB::transaction(function () use ($existing, $event, $user, $data) {
                $proposal = $existing ?? new SpeakerProposal(['event_id' => $event->id, 'user_id' => $user->id]);
                $proposal->fill($data + ['status' => SpeakerProposal::PENDING]);
                $proposal->forceFill(['decision_note' => null, 'decided_by' => null, 'decided_at' => null])->save();

                AuditLog::record('proposal.submitted', $user->name.' proposed "'.$proposal->topic.'" for "'.$event->title.'"', subject: $event, new: ['topic' => $proposal->topic]);

                return $proposal;
            });
        } catch (UniqueConstraintViolationException) {
            return back()->with('error', 'You have already sent a proposal for this event.');
        }

        Notification::send(Recipients::eventOrganisers($event), new SpeakerProposalReceived($proposal));

        return redirect()->route('events.show', $event)->with('success', 'Proposal sent. The organisers will let you know their decision.');
    }

    /** Only the speaker who sent it can withdraw a proposal, and only while it is still under review. */
    public function withdraw(Request $request, SpeakerProposal $proposal): RedirectResponse
    {
        abort_unless($proposal->user_id === $request->user()->id, 404);

        $withdrawn = DB::transaction(function () use ($proposal) {
            $locked = SpeakerProposal::whereKey($proposal->id)->lockForUpdate()->first();
            if (! $locked->isPending()) {
                return false;
            }
            $locked->update(['status' => SpeakerProposal::WITHDRAWN]);

            return true;
        });

        if (! $withdrawn) {
            return back()->with('error', 'This proposal has already been decided, so it can no longer be withdrawn.');
        }

        AuditLog::record('proposal.withdrawn', $request->user()->name.' withdrew the proposal "'.$proposal->topic.'"', subject: $proposal->event);

        return back()->with('success', 'Proposal withdrawn.');
    }
}
