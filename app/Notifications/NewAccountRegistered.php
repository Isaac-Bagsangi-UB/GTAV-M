<?php

namespace App\Notifications;

use App\Models\User;

/** Someone created an account by signing up (administrators; invited accounts are already known to them). */
class NewAccountRegistered extends SignalNotification
{
    protected string $category = 'admin';

    public function __construct(public User $account) {}

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'admin',
            'title' => 'New account: '.$this->account->name,
            'body' => $this->account->name.($this->account->company ? ' ('.$this->account->company.')' : '').' signed up as a '.$this->account->roleLabel().'.',
            'action' => ['url' => route('admin.users.show', $this->account), 'label' => 'View the account'],
        ];
    }

    public function dedupeKey(): ?string
    {
        return 'user:'.$this->account->id.':registered';
    }
}
