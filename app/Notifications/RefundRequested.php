<?php

namespace App\Notifications;

use App\Models\Registration;

/** For administrators: an attendee asked for a refund. */
class RefundRequested extends SignalNotification
{
    protected string $category = 'review';

    public function __construct(public Registration $registration)
    {
        $this->afterCommit();
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'admin',
            'title' => 'Refund requested',
            'body' => $this->registration->user->name.' asked for $'.number_format((float) $this->registration->refund_amount, 2).' back: '.$this->registration->refund_reason,
            'reference' => $this->registration->reference_code,
            'event' => $this->registration->event->title,
            'resource' => 'Refund',
            'action' => ['url' => route('manage.payments.index', ['tab' => 'refunds']), 'label' => 'Process refund'],
        ];
    }
}
