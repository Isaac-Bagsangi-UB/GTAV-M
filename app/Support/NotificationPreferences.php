<?php

namespace App\Support;

use App\Models\User;

/**
 * What each person chose to receive.
 *
 * Every notification belongs to one category. Essential categories (account and security, tickets and payments,
 * event changes, assignments) are always delivered. The optional ones can be muted; muting stops both the stored
 * notification and the live push, and the work they point to stays on the person's dashboard.
 *
 * Sound and desktop alerts are browser-side choices and are off by default. Email applies only to the few
 * notifications that also send an email, and never to essential ones.
 */
class NotificationPreferences
{
    /**
     * @var array<string, array{label: string, description: string, essential: bool}>
     */
    public const CATEGORIES = [
        'account' => ['label' => 'Account and security', 'description' => 'Sign-in alerts, role and access changes.', 'essential' => true],
        'tickets' => ['label' => 'Tickets and payments', 'description' => 'Registrations, payment decisions, refunds and corrections to your records.', 'essential' => true],
        'events' => ['label' => 'Event changes', 'description' => 'Cancellations, schedule and venue changes for events you are part of.', 'essential' => true],
        'assignments' => ['label' => 'Assignments', 'description' => 'Speaking invitations and sessions, and gate assignments.', 'essential' => true],
        'review' => ['label' => 'Waiting for your review', 'description' => 'Payments, refunds, materials, proposals and invitation answers to look at.', 'essential' => false],
        'milestones' => ['label' => 'Registration milestones', 'description' => 'Events reaching half, 90% and full capacity.', 'essential' => false],
        'reminders' => ['label' => 'Reminders and certificates', 'description' => 'Material deadlines and certificates ready to download.', 'essential' => false],
        'admin' => ['label' => 'Administration', 'description' => 'New accounts, chapter changes and newly published events.', 'essential' => false],
    ];

    /**
     * @var array{sound: bool, desktop: bool, email: bool, muted: list<string>}
     */
    public const DEFAULTS = ['sound' => false, 'desktop' => false, 'email' => true, 'muted' => []];

    /**
     * The person's choices, with defaults for anything not set.
     *
     * @return array{sound: bool, desktop: bool, email: bool, muted: list<string>}
     */
    public static function for(User $user): array
    {
        $saved = is_array($user->notification_preferences) ? $user->notification_preferences : [];

        return [
            'sound' => (bool) ($saved['sound'] ?? self::DEFAULTS['sound']),
            'desktop' => (bool) ($saved['desktop'] ?? self::DEFAULTS['desktop']),
            'email' => (bool) ($saved['email'] ?? self::DEFAULTS['email']),
            'muted' => self::optional(array_values((array) ($saved['muted'] ?? []))),
        ];
    }

    /** Whether a notification of this category reaches the person in the app. */
    public static function wants(User $user, string $category): bool
    {
        return self::isEssential($category) || ! in_array($category, self::for($user)['muted'], true);
    }

    public static function isEssential(string $category): bool
    {
        return self::CATEGORIES[$category]['essential'] ?? true;
    }

    /**
     * The categories a person may mute.
     *
     * @return array<string, array{label: string, description: string, essential: bool}>
     */
    public static function optionalCategories(): array
    {
        return array_filter(self::CATEGORIES, fn (array $category) => ! $category['essential']);
    }

    /**
     * Keeps only optional categories, so an essential one can never be muted.
     *
     * @param  array<int, mixed>  $categories
     * @return list<string>
     */
    public static function optional(array $categories): array
    {
        return array_values(array_intersect(array_keys(self::optionalCategories()), array_map('strval', $categories)));
    }
}
