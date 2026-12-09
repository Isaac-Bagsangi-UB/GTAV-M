<?php

namespace App\Console\Commands;

use App\Models\Material;
use App\Models\SpeakerAssignment;
use App\Notifications\SpeakerMaterialsDue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Reminds each confirmed guest speaker, once, when their materials deadline is less than two days away and they have
 * not submitted anything for that event yet. Cancelled and archived events are skipped.
 */
#[Signature('speakers:remind-materials')]
#[Description('Remind guest speakers whose materials deadline is close and who have not uploaded anything yet')]
class RemindSpeakerMaterials extends Command
{
    /** How far ahead of the deadline the reminder goes out. */
    public const HOURS_BEFORE = 48;

    public function handle(): int
    {
        $sent = 0;

        SpeakerAssignment::query()
            ->where('status', 'confirmed')
            ->whereNull('materials_reminded_at')
            ->whereBetween('materials_due_at', [now(), now()->addHours(self::HOURS_BEFORE)])
            ->whereHas('event', fn ($q) => $q->where('status', '!=', 'cancelled')->whereNull('archived_at'))
            ->with(['event', 'speaker'])
            ->chunkById(200, function ($assignments) use (&$sent) {
                foreach ($assignments as $assignment) {
                    $submitted = Material::where('event_id', $assignment->event_id)->where('uploaded_by', $assignment->user_id)->exists();
                    if (! $submitted && $assignment->speaker?->isActive()) {
                        $assignment->speaker->notify(new SpeakerMaterialsDue($assignment->event, $assignment->materials_due_at));
                        $sent++;
                    }
                    $assignment->forceFill(['materials_reminded_at' => now()])->save();
                }
            });

        $this->info("{$sent} ".str('reminder')->plural($sent).' sent.');

        return self::SUCCESS;
    }
}
