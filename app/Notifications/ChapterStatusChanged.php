<?php

namespace App\Notifications;

use App\Models\Chapter;

/** A chapter was deactivated, reactivated, archived or restored. Sent to its staff and to administrators. */
class ChapterStatusChanged extends SignalNotification
{
    protected string $category = 'account';

    public function __construct(public Chapter $chapter, public string $action, public ?string $reason = null)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        $serious = in_array($this->action, ['deactivate', 'archive'], true);

        return [
            'kind' => $serious ? 'critical' : 'admin',
            'urgent' => $serious && $notifiable->chapter_id === $this->chapter->id,
            'title' => $this->chapter->name.' is now '.mb_strtolower($this->chapter->statusLabel()),
            'body' => match ($this->action) {
                'deactivate' => 'No new events, publishing or staff assignments until it is reactivated. Existing events continue.',
                'archive' => 'The chapter and its events are now read-only. Its history stays in reports.',
                'restore' => 'Restored as inactive. It can be reactivated to start new work.',
                default => 'It can create and publish events and take on staff again.',
            }.($this->reason ? ' Reason: '.$this->reason : ''),
            'reference' => $this->chapter->code,
            'resource' => 'Chapter',
            'action' => $notifiable->isAdmin()
                ? ['url' => route('admin.chapters.show', $this->chapter), 'label' => 'Open chapter']
                : null,
        ];
    }
}
