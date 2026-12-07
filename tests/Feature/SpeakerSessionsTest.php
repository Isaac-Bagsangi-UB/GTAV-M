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
        $this->speaker->sessions()->attach(Event::factory()->create(['title' => 'Lisbon Trade Expo', 'city' => 'Lisbon']), ['topic' => 'Cold chain basics']);
        $this->speaker->sessions()->attach(Event::factory()->create(['title' => 'Oslo Ports Summit', 'city' => 'Oslo']), ['topic' => 'Port automation']);
        $this->speaker->sessions()->attach(Event::factory()->ended()->create(['title' => 'Past Customs Workshop']), ['topic' => 'Tariff updates']);
    }

    public function test_upcoming_sessions_show_by_default_in_the_filter_bar_with_counts(): void
    {
        $this->actingAs($this->speaker)->get(route('speaker.sessions'))
            ->assertOk()
            ->assertSeeInOrder(['<form class="toolbar"', 'class="toolbar-search"', 'Upcoming <em>2</em>', 'Past <em>1</em>', 'All <em>3</em>', 'class="session-grid"'], false)
            ->assertSeeInOrder(['Lisbon Trade Expo', 'Oslo Ports Summit'])
            ->assertSee('Cold chain basics')
            ->assertSee('Materials for attendees')
            ->assertDontSee('Past Customs Workshop');
    }

    public function test_past_sessions_offer_the_certificate(): void
    {
        $this->actingAs($this->speaker)->get(route('speaker.sessions', ['show' => 'past']))
            ->assertOk()
            ->assertSee('Past Customs Workshop')
            ->assertSee('Certificate')
            ->assertDontSee('Lisbon Trade Expo');
    }

    public function test_search_matches_the_topic_and_city(): void
    {
        $this->actingAs($this->speaker)->get(route('speaker.sessions', ['q' => 'automation']))
            ->assertOk()
            ->assertSee('Oslo Ports Summit')
            ->assertDontSee('Lisbon Trade Expo')
            ->assertSee('Clear search');

        $this->actingAs($this->speaker)->get(route('speaker.sessions', ['show' => 'all', 'q' => 'lisbon']))
            ->assertOk()
            ->assertSee('Lisbon Trade Expo')
            ->assertDontSee('Past Customs Workshop');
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
