<?php

namespace App\Notifications;

use App\Models\Event;

/** For a confirmed guest speaker: the event is over and their certificate of appreciation can be downloaded. */
class SpeakerCertificateAvailable extends SignalNotification
{
    protected string $category = 'reminders';

    public function __construct(public Event $event)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'success',
            'title' => 'Speaker certificate available',
            'body' => 'Thank you for speaking at '.$this->event->title.'. Your certificate of appreciation is ready.',
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'action' => ['url' => route('speaker.certificates'), 'label' => 'Download certificate'],
        ];
    }

    public function dedupeKey(): ?string
    {
        return 'event:'.$this->event->id.':speaker-certificate';
    }
}
