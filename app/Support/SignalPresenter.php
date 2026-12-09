<?php

namespace App\Support;

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;

/**
 * Turns a stored notification into the shape the bell, the notification page and the live toasts share.
 * Notifications stored before the Signal design (other payloads) are shown with sensible defaults.
 */
class SignalPresenter
{
    /** @var list<string> */
    public const KINDS = ['success', 'pending', 'failure', 'critical', 'admin', 'security', 'announcement', 'registration', 'qr'];

    /**
     * @return array{id: string, kind: string, category: string, title: string, body: ?string, reference: ?string, event: ?string, action: ?array{url: string, label: string}, urgent: bool, read: bool, created_at: string, ago: string, registration_id: ?int, state: ?string}
     */
    public static function present(DatabaseNotification $notification): array
    {
        $data = $notification->data;
        $kind = in_array($data['kind'] ?? null, self::KINDS, true) ? $data['kind'] : 'announcement';

        return [
            'id' => $notification->id,
            'kind' => $kind,
            'category' => array_key_exists($data['category'] ?? '', NotificationPreferences::CATEGORIES) ? $data['category'] : 'events',
            'title' => (string) ($data['title'] ?? Str::headline(class_basename($notification->type))),
            'body' => $data['body'] ?? $data['message'] ?? $data['reason'] ?? null,
            'reference' => $data['reference'] ?? null,
            'event' => $data['event'] ?? null,
            'action' => isset($data['action']['url']) ? ['url' => (string) $data['action']['url'], 'label' => (string) ($data['action']['label'] ?? 'Open')] : null,
            'urgent' => (bool) ($data['urgent'] ?? false),
            'read' => $notification->read_at !== null,
            'created_at' => $notification->created_at->toIso8601String(),
            'ago' => $notification->created_at->diffForHumans(),
            'registration_id' => isset($data['registration_id']) ? (int) $data['registration_id'] : null,
            'state' => $data['state'] ?? null,
        ];
    }
}
