<?php

namespace App\Notifications;

/** Something about an account's security that its owner, or administrators, should know straight away. */
class SecurityAlert extends SignalNotification
{
    protected string $category = 'account';

    public function __construct(public string $title, public string $body, public ?string $actionUrl = null, public ?string $actionLabel = null)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'security',
            'urgent' => true,
            'title' => $this->title,
            'body' => $this->body,
            'action' => $this->actionUrl ? ['url' => $this->actionUrl, 'label' => $this->actionLabel ?? 'Review'] : null,
        ];
    }
}
