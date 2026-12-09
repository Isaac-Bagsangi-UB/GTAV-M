<?php

namespace App\Notifications\Channels;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;

/**
 * The database channel, safe to run twice.
 *
 * A notification that names its business event (dedupeKey) is stored once per person: a retried action or a queued
 * job that runs again finds the unique index already holding it and stores nothing. The same notification id written
 * twice (a retried job) is skipped the same way.
 */
class IdempotentDatabaseChannel extends DatabaseChannel
{
    public function send($notifiable, Notification $notification): mixed
    {
        try {
            return parent::send($notifiable, $notification);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildPayload($notifiable, Notification $notification): array
    {
        return parent::buildPayload($notifiable, $notification) + [
            'dedupe_key' => method_exists($notification, 'dedupeKey') ? $notification->dedupeKey() : null,
        ];
    }
}
