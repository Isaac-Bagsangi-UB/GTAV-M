<?php

namespace App\Notifications;

use App\Models\Event;
use Carbon\CarbonInterface;

/** For a confirmed guest speaker who has not submitted anything yet: their materials deadline is close. */
class SpeakerMaterialsDue extends SignalNotification
{
    protected string $category = 'reminders';

    public function __construct(public Event $event, public CarbonInterface $dueAt)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'pending',
            'title' => 'Materials due '.$this->dueAt->format('M j, g:i A'),
            'body' => 'Upload your slides or handouts for '.$this->event->title.' before the deadline.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'action' => ['url' => route('speaker.sessions.show', $this->event).'#materials', 'label' => 'Upload materials'],
        ];
    }
}
