<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Services\EventLifecycle;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Moves events to their current lifecycle stage as dates pass (registration opens and closes, the event starts
 * and ends) and records each automatic change in the audit log. Requests always work out the live stage
 * themselves, so this keeps the stored stage, list filters and history in step between visits.
 */
#[Signature('events:sync-phases')]
#[Description('Record events moving to their next lifecycle stage as their dates pass')]
class SyncEventPhases extends Command
{
    public function handle(EventLifecycle $lifecycle): int
    {
        $changed = 0;

        Event::whereNull('archived_at')
            ->withCount(['confirmedRegistrations', 'pendingRegistrations'])
            ->chunkById(200, function ($events) use ($lifecycle, &$changed) {
                foreach ($events as $event) {
                    $changed += (int) $lifecycle->syncPhase($event);
                }
            });

        $this->info("{$changed} ".str('event')->plural($changed).' moved to a new stage.');

        return self::SUCCESS;
    }
}
