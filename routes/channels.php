<?php

use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

/*
 | Private channels. Each callback decides on the server who may listen; anything confidential goes only to these.
 | Deactivated accounts are signed out and cannot authorise, but the check is repeated here as well.
 | Public channels ("events.{id}", seat counts of public events) need no entry.
 */

// A person's own notifications.
Broadcast::channel('App.Models.User.{id}', fn (User $user, int|string $id) => $user->isActive() && (int) $user->id === (int) $id);

// An event's gate: its assigned gate staff, its chapter's managers and administrators (the attendance rule).
Broadcast::channel('events.{event}.gate', fn (User $user, Event $event) => $user->isActive()
    && Gate::forUser($user)->allows('view-event-attendance', $event));
