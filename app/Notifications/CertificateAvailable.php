<?php

namespace App\Notifications;

use App\Models\Registration;

/** An attended event has ended, so its certificate can be downloaded. */
class CertificateAvailable extends SignalNotification
{
    protected string $category = 'reminders';

    public function __construct(public Registration $registration)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return $this->forRegistration($this->registration) + [
            'kind' => 'success',
            'title' => 'Certificate available',
            'body' => 'Thank you for attending '.$this->registration->event->title.'. Your certificate of attendance is ready.',
            'action' => ['url' => route('registrations.index', ['show' => 'past']), 'label' => 'Download certificate'],
        ];
    }

    public function dedupeKey(): ?string
    {
        return 'registration:'.$this->registration->id.':certificate';
    }
}
