<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Notifications\Channels\SafeBroadcastChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * Base for every in-app notification ("GTAV-M Signal").
 *
 * Each one is stored in the notifications table first (the permanent record, the bell and the catch-up feed read
 * it) and then pushed to the recipient's private channel for live delivery. Both carry the same payload, so a
 * client that missed the live push shows exactly the same thing after catching up. Notifications are queued and
 * only sent once the database transaction that caused them has committed.
 *
 * Payload ("signal"):
 *  - kind: success, pending, failure, critical, admin, security, announcement, registration or qr (the look)
 *  - title, body: plain language for the recipient
 *  - reference, event, resource: optional details (record reference, event title, affected record)
 *  - action: optional {url, label} for the next step
 *  - urgent: announced assertively and kept until dismissed (cancellations, security)
 *  - registration_id, state: lets open pages update a registration in place
 */
abstract class SignalNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Email as well, for notifications people must not miss. */
    protected bool $mail = false;

    /**
     * The payload, built for this recipient.
     *
     * @return array<string, mixed>
     */
    abstract public function signal(object $notifiable): array;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return array_values(array_filter(['database', SafeBroadcastChannel::class, $this->mail && method_exists($this, 'toMail') ? 'mail' : null]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->normalized($this->signal($notifiable));
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->normalized($this->signal($notifiable)) + ['created_at' => now()->toIso8601String()]);
    }

    public function databaseType(object $notifiable): string
    {
        return 'signal';
    }

    public function broadcastType(): string
    {
        return 'signal';
    }

    /** Deactivated accounts receive nothing, even if they were chosen before being deactivated. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return ! method_exists($notifiable, 'isActive') || $notifiable->isActive();
    }

    /**
     * The registration details every attendee-facing notification shares.
     *
     * @return array<string, mixed>
     */
    protected function forRegistration(Registration $registration): array
    {
        return [
            'registration_id' => $registration->id,
            'state' => $registration->transactionState(),
            'reference' => $registration->reference_code,
            'event' => $registration->event->title,
        ];
    }

    /**
     * @param  array<string, mixed>  $signal
     * @return array<string, mixed>
     */
    private function normalized(array $signal): array
    {
        return $signal + ['kind' => 'announcement', 'urgent' => false, 'body' => null, 'action' => null];
    }
}
