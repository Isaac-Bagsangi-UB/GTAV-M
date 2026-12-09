<?php

namespace App\Notifications;

use App\Models\AccountInvitation as Invitation;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email an administrator's invitation sends: who invited the person, the access offered, and a single-use link
 * (valid for auth.invitations.expire minutes) to choose a password. No account exists until the link is used, and
 * no password is ever emailed. Sent to the invited address, which has no account yet.
 */
class AccountInvitation extends Notification
{
    use Queueable;

    public function __construct(public Invitation $invitation, public string $token) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invitation = $this->invitation;
        $hours = intdiv((int) config('auth.invitations.expire'), 60);
        $access = $invitation->roleLabel().($invitation->chapter ? ', '.$invitation->chapter->name : '');

        return (new MailMessage)
            ->subject('You have been invited to '.config('app.name'))
            ->greeting('Hello '.$invitation->first_name.',')
            ->line(($invitation->inviter ? $invitation->inviter->name.' has' : 'An administrator has').' invited you to join '.config('app.name').'.')
            ->line('Access: '.$access.'. Sign-in email: '.$invitation->email.'.')
            ->action('Set up my account', $this->url())
            ->line('The link works once and expires in '.$hours.' hours. If it expires, ask your administrator to send a new invitation.')
            ->line('If you were not expecting this email, you can ignore it: no account is created unless you open the link and choose a password.');
    }

    public function url(): string
    {
        return route('invitation.show', ['token' => $this->token]);
    }
}
