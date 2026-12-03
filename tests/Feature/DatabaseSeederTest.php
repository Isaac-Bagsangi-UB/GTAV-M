<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_accounts_seeder_creates_accounts_and_can_be_repeated(): void
    {
        $this->seed(DemoAccountsSeeder::class);
        $this->seed(DemoAccountsSeeder::class);

        $this->assertSame(20, User::where('email', 'like', '%@gtavm.test')->count());
        $this->assertSame(8, Chapter::count());
        $this->assertSame([
            'East Asia',
            'Europe',
            'North America',
            'North Asia',
            'South America',
            'South Asia',
            'South East Asia',
            'West Asia',
        ], Chapter::orderBy('name')->pluck('name')->all());
        $this->assertDatabaseHas('users', [
            'email' => 'admin@gtavm.test',
            'first_name' => 'Amara',
            'last_name' => 'Okafor',
            'role' => User::ROLE_ADMIN,
        ]);
        $this->assertDatabaseHas('users', [
            'email' => 'attendee@gtavm.test',
            'role' => User::ROLE_ATTENDEE,
        ]);
        $this->assertTrue(Hash::check('password', User::where('email', 'admin@gtavm.test')->value('password')));
    }

    public function test_demo_accounts_seeder_merges_legacy_chapters_without_losing_events_or_users(): void
    {
        $legacyChapter = Chapter::factory()->create(['name' => 'Northern Luzon Chapter', 'code' => 'L0000001']);
        $philippinesChapter = Chapter::factory()->create(['name' => 'Philippines Chapter', 'code' => 'PH']);
        $philippinesManager = User::factory()->chapterManager($philippinesChapter)->create();
        $legacyEvent = Event::factory()->for($legacyChapter)->create();
        $philippinesEvent = Event::factory()->for($philippinesChapter)->create();

        $this->seed(DemoAccountsSeeder::class);

        $southeastAsiaId = Chapter::where('code', 'SEA')->value('id');
        $this->assertDatabaseHas('events', ['id' => $legacyEvent->id, 'chapter_id' => $southeastAsiaId]);
        $this->assertDatabaseHas('events', ['id' => $philippinesEvent->id, 'chapter_id' => $southeastAsiaId]);
        $this->assertDatabaseHas('users', ['id' => $philippinesManager->id, 'chapter_id' => $southeastAsiaId]);
        $this->assertDatabaseMissing('chapters', ['code' => 'L0000001']);
        $this->assertDatabaseMissing('chapters', ['code' => 'PH']);
        $this->assertSame(8, Chapter::count());
    }

    public function test_the_seeder_creates_over_a_thousand_consistent_records(): void
    {
        Storage::fake('local');
        Http::fake(fn () => throw new ConnectionException('No internet in tests.'));

        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseHas('users', [
            'email' => 'attendee@gtavm.test',
            'first_name' => 'Jordan',
            'last_name' => 'Reyes',
        ]);

        $total = collect(['users', 'chapters', 'events', 'registrations', 'check_ins', 'event_speaker', 'materials'])
            ->sum(fn (string $table) => DB::table($table)->count());
        $this->assertGreaterThanOrEqual(1000, $total);

        // Capacity rule holds for every seeded event.
        Event::withCount('confirmedRegistrations')->get()
            ->each(fn (Event $e) => $this->assertLessThanOrEqual($e->capacity, $e->confirmed_registrations_count, $e->title));

        // Every ticket marked as checked in has a matching successful gate scan.
        $this->assertSame(0, Registration::whereNotNull('checked_in_at')
            ->whereDoesntHave('checkIns', fn ($q) => $q->where('result', 'admitted'))
            ->count());

        // Nobody holds two live tickets for the same event.
        $this->assertSame(0, Registration::where('status', Registration::CONFIRMED)
            ->select('user_id', 'event_id')->groupBy('user_id', 'event_id')->havingRaw('count(*) > 1')->get()->count());
    }

    public function test_the_seeder_adds_one_venue_photo_per_city_when_online(): void
    {
        Storage::fake('local');
        $photo = file_get_contents(base_path('tests/Fixtures/venue.jpg'));
        Http::fake(['commons.wikimedia.org/*' => Http::response($photo, 200, ['Content-Type' => 'image/jpeg'])]);

        $this->seed(DatabaseSeeder::class);

        foreach (['Singapore', 'Rotterdam', 'Houston', 'Manila', 'Cebu City', 'Davao City', 'Baguio City'] as $city) {
            $events = Event::where('city', $city)->get();
            $this->assertNotEmpty($events, $city);
            $this->assertTrue($events->every(fn (Event $e) => $e->cover_path && str_contains($e->cover_credit, 'Wikimedia Commons')), $city);
            Storage::disk('local')->assertExists($events->first()->cover_path);
        }
        Http::assertSentCount(7);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'Special:FilePath') && $request->hasHeader('User-Agent'));
    }

    public function test_the_south_east_asia_chapter_has_philippine_events_across_the_country(): void
    {
        Storage::fake('local');
        Http::fake(fn () => throw new ConnectionException('No internet in tests.'));

        $this->seed(DatabaseSeeder::class);

        $cities = Event::whereHas('chapter', fn ($q) => $q->where('code', 'SEA'))->pluck('city')->unique()->values()->all();
        $philippineCities = array_values(array_intersect($cities, ['Manila', 'Cebu City', 'Davao City', 'Baguio City']));
        $this->assertEqualsCanonicalizing(['Manila', 'Cebu City', 'Davao City', 'Baguio City'], $philippineCities);
        $this->assertContains('Singapore', $cities);
        $this->assertSame(0, Event::whereNotNull('cover_path')->count(), 'offline seeding falls back to drawn covers');
    }
}
