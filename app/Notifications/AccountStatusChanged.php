<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * An administrator suspended, deactivated or reactivated the account.
 *
 * A suspended or deactivated person is signed out and cannot see the app, so they are told by email only. A
 * reactivated person is told in the app and by email.
 */
class AccountStatusChanged extends SignalNotification
{
    public const SUSPENDED = 'suspended';

    public const DEACTIVATED = 'deactivated';

    public const REACTIVATED = 'reactivated';

    protected string $category = 'account';

    public function __construct(public string $status, public ?string $reason = null)
    {
        $this->mail = true;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->status === self::REACTIVATED ? parent::via($notifiable) : ['mail'];
    }

    /** The email about a block is sent although the account is no longer active. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->status !== self::REACTIVATED || parent::shouldSend($notifiable, $channel);
    }

    public function signal(object $notifiable): array
    {
        return [
            'kind' => 'security',
            'title' => 'Your account is active again',
            'body' => 'You can sign in and use GTAV-M as before'.($this->reason ? '. Note from the administrator: '.$this->reason : '').'.',
            'action' => ['url' => route('profile.edit'), 'label' => 'Review my account'],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting('Hello '.$notifiable->first_name.',');

        return match ($this->status) {
            self::REACTIVATED => $mail->subject('Your GTAV-M account is active again')
                ->line('An administrator reactivated your account. You can sign in again.')
                ->action('Sign in', route('login')),
            default => $mail->subject('Your GTAV-M account was '.$this->status)
                ->line('An administrator '.$this->status.' your account, so you have been signed out and cannot sign in for now.')
                ->line('Reason: '.$this->reason)
                ->line('If you think this is a mistake, contact your chapter or the event administrators.'),
        };
    }
}
