<?php

namespace App\Notifications\Channels;

use App\Support\Realtime;
use Illuminate\Notifications\Channels\BroadcastChannel;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * The broadcast channel, made safe: if Reverb cannot be reached, the error is reported and the notification
 * still counts as delivered, because its database copy (written first) is what clients read when they catch up.
 * While Reverb is known to be unreachable, live pushes are skipped instead of waiting for a timeout each time.
 */
class SafeBroadcastChannel extends BroadcastChannel
{
    public function send($notifiable, Notification $notification): mixed
    {
        if (! Realtime::available()) {
            return null;
        }

        try {
            return parent::send($notifiable, $notification);
        } catch (Throwable $e) {
            Realtime::pause($e);

            return null;
        }
    }
}
