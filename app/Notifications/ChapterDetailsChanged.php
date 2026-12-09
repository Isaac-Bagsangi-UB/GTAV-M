<?php

namespace App\Notifications;

use App\Models\Chapter;
use App\Models\User;

/**
 * A chapter was created (the other administrators hear of it) or its details were edited (its managers hear what
 * changed, since their events and reports show the new name or code).
 */
class ChapterDetailsChanged extends SignalNotification
{
    protected string $category = 'admin';

    /**
     * @param  list<string>  $fields  the edited fields, empty for a new chapter
     */
    public function __construct(public Chapter $chapter, public bool $created, public array $fields = []) {}

    public function signal(object $notifiable): array
    {
        $isAdmin = $notifiable instanceof User && $notifiable->isAdmin();

        return [
            'kind' => 'admin',
            'title' => ($this->created ? 'New chapter: ' : 'Chapter updated: ').$this->chapter->name,
            'body' => $this->created
                ? $this->chapter->name.' ('.$this->chapter->code.') was added'.($this->chapter->region ? ' for '.$this->chapter->region : '').'.'
                : 'Changed: '.implode(', ', $this->fields).'. Your events and reports now show the new details.',
            'action' => $isAdmin
                ? ['url' => route('admin.chapters.show', $this->chapter), 'label' => 'Open the chapter']
                : ['url' => route('manage.dashboard'), 'label' => 'Open my dashboard'],
        ];
    }
}
