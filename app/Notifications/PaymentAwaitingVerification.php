<?php

namespace App\Notifications;

use App\Models\Registration;

/** For the event's chapter managers and administrators: a payment needs checking. */
class PaymentAwaitingVerification extends SignalNotification
{
    protected string $category = 'review';

    public function __construct(public Registration $registration)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        $registration = $this->registration;

        return [
            'kind' => 'admin',
            'title' => 'Payment to verify',
            'body' => $registration->user->name.' paid $'.number_format((float) $registration->amount_paid, 2).' by '
                .mb_strtolower((string) $registration->paymentMethodLabel()).', reference '.$registration->payment_reference.'.',
            'reference' => $registration->reference_code,
            'event' => $registration->event->title,
            'resource' => 'Registration',
            'action' => ['url' => route('manage.payments.index'), 'label' => 'Review payments'],
        ];
    }
}
