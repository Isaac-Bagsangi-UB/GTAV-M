<?php

namespace App\Notifications;

use App\Models\Registration;
use Illuminate\Notifications\Messages\MailMessage;

/** The attendee's refund was paid back or declined. */
class RefundProcessed extends SignalNotification
{
    protected string $category = 'tickets';

    public function __construct(public Registration $registration, public bool $forOrganisers = false)
    {
        $this->afterCommit();
        $this->mail = ! $forOrganisers;
        $this->category = $forOrganisers ? 'review' : 'tickets';
    }

    public function signal(object $notifiable): array
    {
        $refunded = $this->registration->refund_status === Registration::REFUND_REFUNDED;
        $amount = '$'.number_format((float) $this->registration->refunded_amount, 2);

        if ($this->forOrganisers) {
            return [
                'kind' => 'admin',
                'title' => 'Refund processed: '.$this->registration->reference_code,
                'body' => $amount.' was refunded for '.$this->registration->event->title.'. Your revenue figures are updated.',
                'reference' => $this->registration->reference_code,
                'event' => $this->registration->event->title,
                'action' => ['url' => route('manage.events.show', $this->registration->event), 'label' => 'Open the event'],
            ];
        }

        return $this->forRegistration($this->registration) + [
            'kind' => $refunded ? 'success' : 'failure',
            'title' => $refunded ? 'Refund completed' : 'Refund declined',
            'body' => $refunded
                ? 'Your refund of '.$amount.' for '.$this->registration->event->title.' was processed.'
                : 'Your refund request for '.$this->registration->event->title.' was declined'.($this->registration->refund_note ? ': '.$this->registration->refund_note : '.'),
            'action' => ['url' => route('registrations.index', ['show' => 'cancelled']), 'label' => 'See the registration'],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $refunded = $this->registration->refund_status === Registration::REFUND_REFUNDED;

        return (new MailMessage)
            ->subject(($refunded ? 'Refund completed: ' : 'Refund declined: ').$this->registration->event->title)
            ->greeting('Hello '.$notifiable->first_name.',')
            ->line($refunded
                ? 'Your refund of $'.number_format((float) $this->registration->refunded_amount, 2).' was processed.'
                : 'Your refund request was declined. '.($this->registration->refund_note ?? ''))
            ->action('See your registrations', route('registrations.index', ['show' => 'cancelled']));
    }
}
