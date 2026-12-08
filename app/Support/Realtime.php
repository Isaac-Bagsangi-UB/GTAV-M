<?php

namespace App\Support;

use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sends live updates without ever letting the WebSocket server break, or slow down, the action that caused them.
 *
 * The change itself is already saved when this runs. If Reverb is stopped or unreachable, the failure is reported
 * and live pushes pause for a minute, so the next requests (a gate scan, a registration) do not each wait for the
 * connection timeout. Open pages keep up meanwhile from the server: the notification feed and the status endpoints.
 */
class Realtime
{
    private const PAUSE_KEY = 'realtime:unreachable';

    private const PAUSE_SECONDS = 60;

    public static function broadcast(ShouldBroadcast $event): void
    {
        if (! self::available()) {
            return;
        }

        try {
            broadcast($event);
        } catch (Throwable $e) {
            self::pause($e);
        }
    }

    /** False for a minute after the WebSocket server could not be reached. */
    public static function available(): bool
    {
        return ! Cache::has(self::PAUSE_KEY);
    }

    public static function pause(Throwable $e): void
    {
        report($e);
        Cache::put(self::PAUSE_KEY, true, now()->addSeconds(self::PAUSE_SECONDS));
    }
}
