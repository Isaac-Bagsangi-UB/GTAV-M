<?php

namespace App\Notifications;

use App\Models\Registration;
use Illuminate\Notifications\Messages\MailMessage;

/** The attendee's ticket is ready: a free registration, or a paid one whose payment was just verified. */
class RegistrationConfirmed extends SignalNotification
{
    protected string $category = 'tickets';

    public function __construct(public Registration $registration, public bool $paymentVerified = false)
    {
        $this->afterCommit();
        $this->mail = $paymentVerified;
    }

    public function signal(object $notifiable): array
    {
        $event = $this->registration->event;

        return $this->forRegistration($this->registration) + [
            'kind' => 'registration',
            'title' => $this->paymentVerified ? 'Payment verified: your ticket is ready' : 'You are registered',
            'body' => ($this->paymentVerified ? 'Your payment of $'.number_format((float) $this->registration->amount_paid, 2).' was verified. ' : '')
                .'Your entry pass for '.$event->title.' ('.$event->starts_at->format('M j, Y').') is ready to download.',
            'action' => ['url' => route('registrations.index'), 'label' => 'Open my passes'],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Ticket ready: '.$this->registration->event->title)
            ->greeting('Hello '.$notifiable->first_name.',')
            ->line('Your payment for "'.$this->registration->event->title.'" was verified. Reference: '.$this->registration->reference_code.'.')
            ->action('Download your entry pass', route('registrations.index'));
    }
}
