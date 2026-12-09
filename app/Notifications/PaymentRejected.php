<?php

namespace App\Notifications;

use App\Models\Registration;
use Illuminate\Notifications\Messages\MailMessage;

/** The attendee's payment could not be accepted; the seat was released. */
class PaymentRejected extends SignalNotification
{
    protected string $category = 'tickets';

    public function __construct(public Registration $registration)
    {
        $this->afterCommit();
        $this->mail = true;
    }

    public function signal(object $notifiable): array
    {
        return $this->forRegistration($this->registration) + [
            'kind' => 'failure',
            'title' => 'Payment not accepted',
            'body' => 'We could not verify your payment for '.$this->registration->event->title.': '.$this->registration->rejection_reason
                .' Your seat was released. You can register again with a corrected payment reference.',
            'action' => ['url' => route('events.show', $this->registration->event), 'label' => 'Register again'],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Payment not accepted: '.$this->registration->event->title)
            ->greeting('Hello '.$notifiable->first_name.',')
            ->line('We could not verify your payment (reference '.$this->registration->payment_reference.').')
            ->line('Reason: '.$this->registration->rejection_reason)
            ->action('Register again', route('events.show', $this->registration->event));
    }
}
