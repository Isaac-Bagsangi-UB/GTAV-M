<?php

namespace App\Notifications;

use App\Models\SpeakerProposal;

/** For an event's organisers: a guest speaker sent a proposal to speak. */
class SpeakerProposalReceived extends SignalNotification
{
    protected string $category = 'review';

    public function __construct(public SpeakerProposal $proposal)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        $event = $this->proposal->event;

        return [
            'kind' => 'admin',
            'title' => 'New speaker proposal for '.$event->title,
            'body' => $this->proposal->speaker->name.' proposed "'.$this->proposal->topic.'".',
            'event' => $event->title,
            'event_id' => $event->id,
            'resource' => 'Speaker proposal',
            'action' => ['url' => route('manage.events.show', $event).'#speaker-proposals', 'label' => 'Review proposal'],
        ];
    }
}
