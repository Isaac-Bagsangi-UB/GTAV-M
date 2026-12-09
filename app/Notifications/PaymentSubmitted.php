<?php

namespace App\Notifications;

use App\Models\Registration;

/** The attendee's paid registration was received and is waiting for the payment check. */
class PaymentSubmitted extends SignalNotification
{
    protected string $category = 'tickets';

    public function __construct(public Registration $registration)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return $this->forRegistration($this->registration) + [
            'kind' => 'pending',
            'title' => 'Payment awaiting verification',
            'body' => 'Your seat at '.$this->registration->event->title.' is held while the organisers check your '
                .mb_strtolower((string) $this->registration->paymentMethodLabel()).' ('.$this->registration->payment_reference.'). Your ticket is issued once it is verified.',
            'action' => ['url' => route('registrations.index'), 'label' => 'Track it in my passes'],
        ];
    }
}
