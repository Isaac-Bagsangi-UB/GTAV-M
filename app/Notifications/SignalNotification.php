<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Models\User;
use App\Notifications\Channels\IdempotentDatabaseChannel;
use App\Notifications\Channels\SafeBroadcastChannel;
use App\Support\NotificationPreferences;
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
 * only sent once the database transaction that caused them has committed (queue connections use after_commit), so a
 * failed or rolled-back action never notifies anyone.
 *
 * Each notification belongs to a category (see NotificationPreferences): essential ones always arrive, optional
 * ones respect the person's choices. One that reports a one-time business event names it in dedupeKey(), and is
 * then stored and pushed once per person however often the action or its queued job runs.
 *
 * Payload ("signal"):
 *  - kind: success, pending, failure, critical, admin, security, announcement, registration or qr (the look)
 *  - category: the preference group it belongs to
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

    /** The preference group (a key of NotificationPreferences::CATEGORIES). */
    protected string $category = 'events';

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
        return array_values(array_filter([IdempotentDatabaseChannel::class, SafeBroadcastChannel::class, $this->mail && method_exists($this, 'toMail') ? 'mail' : null]));
    }

    public function category(): string
    {
        return $this->category;
    }

    /** The one-time business event this reports, such as "event:12:cancelled"; null when it may repeat. */
    public function dedupeKey(): ?string
    {
        return null;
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

    /**
     * Deactivated accounts receive nothing, even if they were chosen before being deactivated. Optional categories
     * follow the person's preferences, and a business event already delivered to them is not delivered again.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (method_exists($notifiable, 'isActive') && ! $notifiable->isActive()) {
            return false;
        }
        if (! $notifiable instanceof User) {
            return true;
        }
        if ($channel === 'mail') {
            return NotificationPreferences::isEssential($this->category) || NotificationPreferences::for($notifiable)['email'];
        }
        if (! NotificationPreferences::wants($notifiable, $this->category)) {
            return false;
        }

        $key = $this->dedupeKey();
        if ($key === null) {
            return true;
        }
        $stored = $notifiable->notifications();

        // Stored already: skip. Pushed live only when this very notification was the one stored (not a repeat).
        return $channel === IdempotentDatabaseChannel::class
            ? ! $stored->where('dedupe_key', $key)->exists()
            : $stored->whereKey($this->id)->exists();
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
        return $signal + ['kind' => 'announcement', 'category' => $this->category, 'urgent' => false, 'body' => null, 'action' => null];
    }
}
