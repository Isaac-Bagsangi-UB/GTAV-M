<?php

namespace App\Notifications;

use App\Models\Event;

/**
 * An event went live. Its organisers (the chapter's managers and administrators) hear it as administration news;
 * its confirmed speakers and assigned gate staff hear that the event they are part of is now open to attendees.
 */
class EventPublished extends SignalNotification
{
    public const ORGANISER = 'organiser';

    public const SPEAKER = 'speaker';

    public const GATE = 'gate';

    public function __construct(public Event $event, public string $audience = self::ORGANISER)
    {
        $this->category = $audience === self::ORGANISER ? 'admin' : 'assignments';
    }

    public function signal(object $notifiable): array
    {
        $when = $this->event->dateRange().' at '.$this->event->venue;

        return [
            'kind' => $this->audience === self::ORGANISER ? 'admin' : 'announcement',
            'title' => 'Published: '.$this->event->title,
            'body' => match ($this->audience) {
                self::SPEAKER => 'The event you are speaking at is now open for registration. '.$when.'.',
                self::GATE => 'An event you scan tickets for is now open for registration. '.$when.'.',
                default => 'Now open for registration in '.($this->event->chapter?->name ?? 'its chapter').'. '.$when.'.',
            },
            'event' => $this->event->title,
            'event_id' => $this->event->id,
            'action' => match ($this->audience) {
                self::SPEAKER => ['url' => route('speaker.sessions.show', $this->event), 'label' => 'Open my session'],
                self::GATE => ['url' => route('gate.events'), 'label' => 'See my events'],
                default => ['url' => route('manage.events.show', $this->event), 'label' => 'Open the event'],
            },
        ];
    }

    /** Publishing twice in a row (a double click, a retry) tells people once; publishing again after unpublishing tells them again. */
    public function dedupeKey(): ?string
    {
        return 'event:'.$this->event->id.':published:'.$this->event->updated_at?->timestamp;
    }
}
