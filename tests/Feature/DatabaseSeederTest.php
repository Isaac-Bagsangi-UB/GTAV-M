<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Database\Seeders\CoverPhotoSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        Http::preventStrayRequests();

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

        // A confirmed ticket was paid and verified, or was free: never still awaiting payment.
        $this->assertSame(0, Registration::where('status', Registration::CONFIRMED)->where('payment_status', Registration::PAYMENT_PENDING)->count());

        // Nobody holds two live tickets for the same event.
        $this->assertSame(0, Registration::where('status', Registration::CONFIRMED)
            ->select('user_id', 'event_id')->groupBy('user_id', 'event_id')->havingRaw('count(*) > 1')->get()->count());

        // Demo accounts sign straight in: none is held at the confirm-email page.
        $this->assertSame(0, User::where('email', 'like', '%@gtavm.test')->whereNull('email_verified_at')->count());

        // Running the seeder again changes nothing instead of failing or duplicating records.
        $before = collect(['users', 'chapters', 'events', 'registrations', 'check_ins'])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()]);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($before->all(), $before->map(fn (int $count, string $table) => DB::table($table)->count())->all());
    }

    public function test_the_seeder_adds_the_bundled_venue_photo_for_each_city_without_internet(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();

        $this->seed(DatabaseSeeder::class);

        foreach (array_keys(CoverPhotoSeeder::PHOTOS) as $city) {
            $events = Event::where('city', $city)->get();
            $this->assertNotEmpty($events, $city);
            $this->assertTrue($events->every(fn (Event $e) => $e->cover_path && str_contains($e->cover_credit, 'Wikimedia Commons')), $city);
            Storage::disk('local')->assertExists($events->first()->cover_path);
        }
        Http::assertNothingSent();
    }

    public function test_the_cover_photo_seeder_keeps_covers_a_manager_uploaded(): void
    {
        Storage::fake('local');
        $uploaded = Event::factory()->create(['city' => 'Houston', 'cover_path' => 'event-covers/9/hall.jpg', 'cover_credit' => 'Photo: Jane Cruz']);
        $plain = Event::factory()->create(['city' => 'Houston']);

        $this->seed(CoverPhotoSeeder::class);

        $this->assertSame('event-covers/9/hall.jpg', $uploaded->fresh()->cover_path);
        $this->assertSame('event-covers/demo/houston.jpg', $plain->fresh()->cover_path);
        Storage::disk('local')->assertExists('event-covers/demo/houston.jpg');
    }

    public function test_the_south_east_asia_chapter_has_philippine_events_across_the_country(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();

        $this->seed(DatabaseSeeder::class);

        $cities = Event::whereHas('chapter', fn ($q) => $q->where('code', 'SEA'))->pluck('city')->unique()->values()->all();
        $philippineCities = array_values(array_intersect($cities, ['Manila', 'Cebu City', 'Davao City', 'Baguio City']));
        $this->assertEqualsCanonicalizing(['Manila', 'Cebu City', 'Davao City', 'Baguio City'], $philippineCities);
        $this->assertContains('Singapore', $cities);
    }
}
