<?php

namespace App\Http\Controllers\Speaker;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\User;
use App\Notifications\SpeakerInvitationAnswered;
use App\Support\Recipients;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** A guest speaker's reply to an invitation to speak: nobody appears on a programme without agreeing to it. */
class InvitationController extends Controller
{
    public function accept(Request $request, Event $event): RedirectResponse
    {
        return $this->reply($request, $event, Event::SPEAKER_CONFIRMED, null);
    }

    public function decline(Request $request, Event $event): RedirectResponse
    {
        $data = $request->validate(['response_note' => ['nullable', 'string', 'max:500']]);

        return $this->reply($request, $event, Event::SPEAKER_DECLINED, $data['response_note'] ?? null);
    }

    private function reply(Request $request, Event $event, string $status, ?string $note): RedirectResponse
    {
        $user = $request->user();

        // Only the invited speaker's own open invitation can be answered; anything else is not found.
        abort_unless($event->speakerInvitations()->whereKey($user->id)->exists(), 404);

        if ($blocker = $event->speakerReplyBlocker()) {
            return back()->with('error', $blocker.' The invitation can no longer be answered.');
        }

        $answered = DB::transaction(function () use ($event, $user, $status, $note) {
            $updated = DB::table('event_speaker')
                ->where('event_id', $event->id)
                ->where('user_id', $user->id)
                ->where('status', Event::SPEAKER_INVITED)
                ->update(['status' => $status, 'responded_at' => now(), 'response_note' => $note, 'updated_at' => now()]);

            if ($updated === 0) {
                return false;
            }

            $accepted = $status === Event::SPEAKER_CONFIRMED;
            AuditLog::record(
                $accepted ? 'event.speaker_confirmed' : 'event.speaker_declined',
                $user->name.($accepted ? ' accepted the invitation to speak at "' : ' declined the invitation to speak at "').$event->title.'"'.($note ? '. Note: '.$note : ''),
                subject: $event,
                new: ['status' => $status],
            );

            return true;
        });

        if (! $answered) {
            return back()->with('error', 'This invitation has already been answered.');
        }

        $inviter = User::active()->find($event->speakerInvitations()->whereKey($user->id)->first()?->pivot->invited_by);
        $organisers = Recipients::eventOrganisers($event)->push($inviter)->filter()->unique('id');
        Notification::send($organisers, new SpeakerInvitationAnswered($event, $user, $status === Event::SPEAKER_CONFIRMED, $note));

        return back()->with('success', $status === Event::SPEAKER_CONFIRMED
            ? 'Invitation accepted. '.$event->title.' is now in your sessions.'
            : 'Invitation declined. The organisers have been told.');
    }
}
