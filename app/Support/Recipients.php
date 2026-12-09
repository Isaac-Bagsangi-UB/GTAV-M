<?php

namespace App\Support;

use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who should hear about something, decided on the server from roles, chapters and assignments.
 * Deactivated accounts never receive notifications.
 */
class Recipients
{
    /** @return Collection<int, User> */
    public static function administrators(): Collection
    {
        return User::active()->where('role', User::ROLE_ADMIN)->get();
    }

    /** @return Collection<int, User> */
    public static function chapterManagers(?int $chapterId): Collection
    {
        if (! $chapterId) {
            return collect();
        }

        return User::active()->where('role', User::ROLE_MANAGER)->where('chapter_id', $chapterId)->get();
    }

    /**
     * The people who run an event: its chapter's managers, or every administrator when the chapter has no manager.
     *
     * @return Collection<int, User>
     */
    public static function eventOrganisers(Event $event): Collection
    {
        $managers = self::chapterManagers($event->chapter_id);

        return $managers->isNotEmpty() ? $managers : self::administrators();
    }

    /**
     * People who may verify an event's payments: its chapter's managers and every administrator.
     *
     * @return Collection<int, User>
     */
    public static function paymentReviewers(Event $event): Collection
    {
        return self::chapterManagers($event->chapter_id)->merge(self::administrators())->unique('id')->values();
    }
}
