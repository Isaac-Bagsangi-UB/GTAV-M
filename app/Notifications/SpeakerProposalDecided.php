<?php

namespace App\Notifications;

use App\Models\SpeakerProposal;

/** For the guest speaker: their proposal was accepted or declined. */
class SpeakerProposalDecided extends SignalNotification
{
    protected string $category = 'assignments';

    public function __construct(public SpeakerProposal $proposal)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        $event = $this->proposal->event;
        $accepted = $this->proposal->status === SpeakerProposal::ACCEPTED;

        return [
            'kind' => $accepted ? 'success' : 'failure',
            'title' => $accepted ? 'Your proposal for '.$event->title.' was accepted' : 'Your proposal for '.$event->title.' was declined',
            'body' => $accepted
                ? '"'.$this->proposal->topic.'" is on the programme for '.$event->dateRange().'. You can now share your materials.'
                : ($this->proposal->decision_note ? 'Note from the organisers: '.$this->proposal->decision_note : 'Thank you for your interest.'),
            'event' => $event->title,
            'event_id' => $event->id,
            'action' => $accepted ? ['url' => route('speaker.sessions.show', $event), 'label' => 'Open my session'] : ['url' => route('speaker.events').'#proposals', 'label' => 'Open my proposals'],
        ];
    }
}
