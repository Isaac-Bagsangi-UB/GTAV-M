<?php

namespace Database\Seeders;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoAccountsSeeder extends Seeder
{
    private const CHAPTERS = [
        ['North America', 'NAM', 'North America', 'amer'],
        ['South America', 'SAM', 'South America', 'sam'],
        ['Europe', 'EUR', 'Europe', 'eur'],
        ['North Asia', 'NAS', 'North Asia', 'nas'],
        ['West Asia', 'WAS', 'West Asia', 'was'],
        ['East Asia', 'EAS', 'East Asia', 'apac'],
        ['South Asia', 'SAS', 'South Asia', 'sas'],
        ['South East Asia', 'SEA', 'South East Asia', 'ph'],
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $chapters = $this->regionalChapters();
        $admin = $this->user('Amara Okafor', 'admin@gtavm.test', User::ROLE_ADMIN, 'Global Trade Association');

        foreach (self::CHAPTERS as [$name, $code, $region, $accountSlug]) {
            $chapter = $chapters[$code];

            $this->user("{$name} Chapter Manager", "manager.{$accountSlug}@gtavm.test", User::ROLE_MANAGER, 'Global Trade Association', $chapter->id);
            $this->user("{$name} Gate Staff", "gate.{$accountSlug}@gtavm.test", User::ROLE_GATE, 'Venue Operations', $chapter->id);
        }

        $this->user('Dr. Helena Vos', 'speaker@gtavm.test', User::ROLE_SPEAKER, 'Northsea Logistics Institute');
        $this->user('Rafael Mendoza', 'speaker2@gtavm.test', User::ROLE_SPEAKER, 'Pacific Customs Advisory');
        $this->user('Jordan Reyes', 'attendee@gtavm.test', User::ROLE_ATTENDEE, 'Reyes Freight Solutions');

        $this->ensureEventPeople($admin);
    }

    /**
     * Re-map the previous demo regions while moving their event and user references.
     *
     * @return array<string, Chapter>
     */
    private function regionalChapters(): array
    {
        $legacySoutheastAsia = Chapter::where('code', 'L0000001')->first();
        $southeastAsia = Chapter::where('code', 'SEA')->first();
        $philippines = Chapter::where('code', 'PH')->first();
        $target = $legacySoutheastAsia ?? $southeastAsia ?? $philippines;

        if ($target) {
            foreach ([$legacySoutheastAsia, $southeastAsia, $philippines] as $chapter) {
                if ($chapter && $chapter->id !== $target->id) {
                    $this->mergeChapter($chapter, $target);
                }
            }

            $target->update([
                'name' => 'South East Asia',
                'code' => 'SEA',
                'region' => 'South East Asia',
            ]);
        }

        $this->renameChapter('APAC', 'EAS', 'East Asia', 'East Asia');
        $this->renameChapter('AMER', 'NAM', 'North America', 'North America');
        $this->renameChapter('EUR', 'EUR', 'Europe', 'Europe');

        $chapters = [];
        foreach (self::CHAPTERS as [$name, $code, $region]) {
            $chapters[$code] = Chapter::updateOrCreate(
                ['code' => $code],
                ['name' => $name, 'region' => $region],
            );
        }

        return $chapters;
    }

    private function renameChapter(string $oldCode, string $newCode, string $name, string $region): void
    {
        $source = Chapter::where('code', $oldCode)->first();
        $target = Chapter::where('code', $newCode)->first();

        if (! $source && ! $target) {
            return;
        }

        $chapter = $target ?? $source;
        if ($source && $target && $source->id !== $target->id) {
            $this->mergeChapter($source, $target);
        }

        $chapter->update(['name' => $name, 'code' => $newCode, 'region' => $region]);
    }

    private function mergeChapter(Chapter $source, Chapter $target): void
    {
        Event::where('chapter_id', $source->id)->update(['chapter_id' => $target->id]);
        User::where('chapter_id', $source->id)->update(['chapter_id' => $target->id]);
        $source->delete();
    }

    /**
     * Give existing events an organiser and gate staff. Speakers are not filled in: a guest speaker is booked by the
     * chapter (or applies), and putting one demo speaker on every event would book them in several cities at once.
     */
    private function ensureEventPeople(User $admin): void
    {
        foreach (Event::with('staff')->orderBy('id')->get() as $event) {
            if (! $event->created_by) {
                $event->update(['created_by' => $admin->id]);
            }

            if ($event->staff->isEmpty()) {
                $gateStaff = User::where('chapter_id', $event->chapter_id)
                    ->where('role', User::ROLE_GATE)
                    ->orderBy('id')
                    ->first();

                if ($gateStaff) {
                    $event->staff()->attach($gateStaff->id, ['assigned_by' => $admin->id]);
                }
            }
        }
    }

    private function user(string $name, string $email, string $role, ?string $company = null, ?int $chapterId = null): User
    {
        $nameParts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lastName = count($nameParts) > 1 ? array_pop($nameParts) : null;

        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'first_name' => implode(' ', $nameParts) ?: $name,
                'last_name' => $lastName,
                'password' => 'password',
                'role' => $role,
                'company' => $company,
                'chapter_id' => $chapterId,
            ],
        );

        // Demo accounts sign straight in: their addresses are confirmed, so no verification email is needed.
        if (! $user->hasVerifiedEmail()) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }
}
