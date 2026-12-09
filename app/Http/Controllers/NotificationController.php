<?php

namespace App\Http\Controllers;

use App\Support\NotificationPreferences;
use App\Support\SignalPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The signed-in person's own notifications. Every lookup goes through $user->notifications(), so nobody can read
 * or mark another person's notification: an unknown or foreign id is a plain 404.
 */
class NotificationController extends Controller
{
    /** How far back each catch-up looks before the time it was given. */
    public const FEED_OVERLAP_SECONDS = 5;

    public function index(Request $request): View
    {
        $filter = $request->query('show') === 'unread' ? 'unread' : 'all';
        $category = array_key_exists((string) $request->query('category'), NotificationPreferences::CATEGORIES) ? (string) $request->query('category') : null;
        $notifications = $request->user()->notifications()
            ->when($filter === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->when($category, fn ($q) => $q->where('data->category', $category))
            ->paginate(20)
            ->withQueryString();

        return view('notifications.index', [
            'notifications' => $notifications->through(fn (DatabaseNotification $n) => SignalPresenter::present($n)),
            'filter' => $filter,
            'category' => $category,
            'categories' => NotificationPreferences::CATEGORIES,
            'unread' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    /**
     * The bell's contents, and the catch-up feed the page polls whenever the live connection is down.
     * "after" (an ISO time the server gave the page) returns what arrived since. The window starts a few seconds
     * earlier, so a notification stored in the same second as the last look is never skipped; the page shows each
     * id only once.
     */
    public function feed(Request $request): JsonResponse
    {
        $request->validate(['after' => ['nullable', 'date']]);
        $user = $request->user();

        $items = $user->notifications()
            ->when($request->query('after'), fn ($q, $after) => $q->where('created_at', '>=', Carbon::parse($after)->setTimezone(config('app.timezone'))->subSeconds(self::FEED_OVERLAP_SECONDS)))
            ->limit(15)
            ->get()
            ->map(fn (DatabaseNotification $n) => SignalPresenter::present($n));

        return response()->json([
            'unread' => $user->unreadNotifications()->count(),
            'items' => $items,
            'now' => now()->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    public function read(Request $request, string $notification): JsonResponse|RedirectResponse
    {
        $record = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $record->markAsRead();

        if ($request->expectsJson()) {
            return response()->json(['unread' => $request->user()->unreadNotifications()->count()]);
        }

        $url = $record->data['action']['url'] ?? null;

        return $url && str_starts_with($url, url('/')) ? redirect()->to($url) : back();
    }

    /**
     * The person's notification choices. Essential categories cannot be muted, whatever is sent.
     */
    public function preferences(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sound' => ['boolean'],
            'desktop' => ['boolean'],
            'email' => ['boolean'],
            'muted' => ['array'],
            'muted.*' => ['string', Rule::in(array_keys(NotificationPreferences::optionalCategories()))],
        ]);

        $request->user()->forceFill(['notification_preferences' => [
            'sound' => $request->boolean('sound'),
            'desktop' => $request->boolean('desktop'),
            'email' => $request->boolean('email'),
            'muted' => NotificationPreferences::optional($data['muted'] ?? []),
        ]])->save();

        return redirect()->to(route('profile.edit').'#notification-settings')->with('success', 'Notification settings saved.');
    }

    public function readAll(Request $request): JsonResponse|RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return $request->expectsJson()
            ? response()->json(['unread' => 0])
            : back()->with('success', 'All notifications are marked as read.');
    }
}
