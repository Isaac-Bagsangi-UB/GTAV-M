<?php

namespace App\Notifications;

use App\Models\User;

/** An administrator changed the person's role or chapter. */
class AccountAccessChanged extends SignalNotification
{
    protected string $category = 'account';

    public function __construct(public string $roleLabel, public ?string $chapterName, public string $reason) {}

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'security',
            'urgent' => true,
            'title' => 'Your access changed',
            'body' => 'You are now a '.$this->roleLabel.($this->chapterName ? ' in '.$this->chapterName : '').'. Reason: '.$this->reason
                .'. Your menu shows what you can do now.',
            'action' => ['url' => $notifiable instanceof User ? route($notifiable->homeRoute()) : route('dashboard'), 'label' => 'Open my dashboard'],
        ];
    }
}
