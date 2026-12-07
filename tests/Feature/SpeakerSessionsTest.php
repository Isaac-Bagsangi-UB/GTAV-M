<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpeakerSessionsTest extends TestCase
{
    use RefreshDatabase;

    private User $speaker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->speaker = User::factory()->speaker()->create();
        $this->speaker->sessions()->attach(Event::factory()->create(['title' => 'Lisbon Trade Expo', 'city' => 'Lisbon', 'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(11)]), ['topic' => 'Cold chain basics']);
        $this->speaker->sessions()->attach(Event::factory()->create(['title' => 'Oslo Ports Summit', 'city' => 'Oslo', 'starts_at' => now()->addDays(20), 'ends_at' => now()->addDays(21)]), ['topic' => 'Port automation']);
        $this->speaker->sessions()->attach(Event::factory()->ended()->create(['title' => 'Past Customs Workshop']), ['topic' => 'Tariff updates']);
    }

    public function test_the_dashboard_greets_the_speaker_and_features_the_next_session(): void
    {
        $this->actingAs($this->speaker)->get(route('speaker.sessions'))
            ->assertOk()
            ->assertSee('Welcome back, '.explode(' ', $this->speaker->name)[0])
            ->assertSeeInOrder(['class="ss-stats"', '3', 'Total sessions', 'Across', '2', 'Upcoming', 'Next on', '1', 'Past', '1 certificate ready'], false)
            ->assertSeeInOrder(['<form class="ss-filters"', 'name="q"', '<select name="type"', 'All types', '<select name="region"', 'All regions'], false)
            ->assertSeeInOrder(['class="ss-featured"', 'Next up', 'Lisbon Trade Expo', 'Your talk: Cold chain basics'], false)
            ->assertSeeInOrder(['class="session-grid"', 'Oslo Ports Summit', 'Port automation', 'Materials for attendees'], false)
            ->assertSeeInOrder(['class="ss-schedule"', 'My schedule', 'Lisbon Trade Expo', 'Oslo Ports Summit'], false)
            ->assertDontSee('Past Customs Workshop');
    }

    public function test_past_sessions_offer_the_certificate(): void
    {
        $this->actingAs($this->speaker)->get(route('speaker.sessions', ['show' => 'past']))
            ->assertOk()
            ->assertSee('Past Customs Workshop')
            ->assertSee('Certificate')
            ->assertDontSee('class="ss-featured"', false)
            ->assertDontSee('Cold chain basics');
    }

    public function test_type_region_and_search_narrow_the_cards(): void
    {
        $oslo = $this->speaker->sessions()->where('title', 'Oslo Ports Summit')->first();
        $oslo->update(['type' => 'summit']);
        $this->speaker->sessions()->where('title', 'Lisbon Trade Expo')->first()->update(['type' => 'expo']);
        $region = strtolower($oslo->chapter->code);

        $this->actingAs($this->speaker)->get(route('speaker.sessions', ['type' => 'summit']))
            ->assertOk()
            ->assertSeeInOrder(['class="ss-featured"', 'Oslo Ports Summit'], false)
            ->assertDontSee('Cold chain basics');

        $this->actingAs($this->speaker)->get(route('speaker.sessions', ['show' => 'all', 'region' => $region]))
            ->assertOk()
            ->assertSeeInOrder(['1', 'Total sessions', 'Across 1 region'])
            ->assertSee('Port automation')
            ->assertDontSee('Cold chain basics');

        $this->actingAs($this->speaker)->get(route('speaker.sessions', ['q' => 'automation']))
            ->assertOk()
            ->assertSee('Port automation')
            ->assertDontSee('Cold chain basics')
            ->assertSee('Clear filters');
    }

    public function test_unknown_filter_values_fall_back_to_upcoming(): void
    {
        $this->actingAs($this->speaker)->get(route('speaker.sessions', ['show' => 'everything']))
            ->assertOk()
            ->assertSee('Lisbon Trade Expo')
            ->assertDontSee('Past Customs Workshop');
    }

    public function test_speakers_only_see_their_own_sessions(): void
    {
        $other = User::factory()->speaker()->create();
        $other->sessions()->attach(Event::factory()->create(['title' => 'Someone Else Summit']));

        $this->actingAs($this->speaker)->get(route('speaker.sessions', ['show' => 'all']))
            ->assertOk()
            ->assertDontSee('Someone Else Summit');
    }
}
