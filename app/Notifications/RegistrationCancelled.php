<?php

namespace App\Notifications;

use App\Models\Registration;

/** The attendee's own confirmation that their registration was cancelled, with the refund step when they paid. */
class RegistrationCancelled extends SignalNotification
{
    protected string $category = 'tickets';

    public function __construct(public Registration $registration) {}

    public function signal(object $notifiable): array
    {
        $paid = $this->registration->payment_status === Registration::PAYMENT_VERIFIED && (float) $this->registration->amount_paid > 0;

        return $this->forRegistration($this->registration) + [
            'kind' => 'announcement',
            'title' => 'Registration cancelled',
            'body' => 'Your registration for '.$this->registration->event->title.' is cancelled and its entry pass no longer works.'
                .($paid ? ' You can request a refund of your payment from your registrations.' : ''),
            'action' => ['url' => route('registrations.index', ['show' => 'cancelled']), 'label' => $paid ? 'Request a refund' : 'See my registrations'],
        ];
    }

    public function dedupeKey(): ?string
    {
        return 'registration:'.$this->registration->id.':cancelled:'.$this->registration->cancelled_at?->timestamp;
    }
}
