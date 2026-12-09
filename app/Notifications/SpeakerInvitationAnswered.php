<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\User;

/** For an event's organisers: a guest speaker accepted or declined their invitation. */
class SpeakerInvitationAnswered extends SignalNotification
{
    protected string $category = 'review';

    public function __construct(public Event $event, public User $speaker, public bool $accepted, public ?string $note = null)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => $this->accepted ? 'success' : 'failure',
            'title' => $this->speaker->name.($this->accepted ? ' will speak at ' : ' declined to speak at ').$this->event->title,
            'body' => $this->accepted
                ? 'They are now on the event programme and can share their materials.'
                : ($this->note ? 'Their note: '.$this->note : 'They did not leave a note. You can invite another speaker.'),
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'resource' => 'Speaker',
            'action' => ['url' => route('manage.events.show', $this->event).'#speakers', 'label' => 'Open event speakers'],
        ];
    }
}
