<?php

namespace App\Http\Controllers;

use App\Support\SignalPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * The signed-in person's own notifications. Every lookup goes through $user->notifications(), so nobody can read
 * or mark another person's notification: an unknown or foreign id is a plain 404.
 */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $filter = $request->query('show') === 'unread' ? 'unread' : 'all';
        $notifications = $request->user()->notifications()
            ->when($filter === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->paginate(20)
            ->withQueryString();

        return view('notifications.index', [
            'notifications' => $notifications->through(fn (DatabaseNotification $n) => SignalPresenter::present($n)),
            'filter' => $filter,
            'unread' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    /**
     * The bell's contents, and the catch-up feed the page polls whenever the live connection is down.
     * "after" (an ISO time) returns only what arrived since the page last looked.
     */
    public function feed(Request $request): JsonResponse
    {
        $request->validate(['after' => ['nullable', 'date']]);
        $user = $request->user();

        $items = $user->notifications()
            ->when($request->query('after'), fn ($q, $after) => $q->where('created_at', '>', Carbon::parse($after)))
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

    public function readAll(Request $request): JsonResponse|RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return $request->expectsJson()
            ? response()->json(['unread' => 0])
            : back()->with('success', 'All notifications are marked as read.');
    }
}
