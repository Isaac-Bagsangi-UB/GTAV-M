<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MyPassesTest extends TestCase
{
    use RefreshDatabase;

    private User $attendee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->attendee = User::factory()->create();
        Registration::factory()->for($this->attendee)->for(Event::factory()->create(['title' => 'Lisbon Trade Expo', 'type' => 'expo', 'city' => 'Lisbon']))->create();
        Registration::factory()->for($this->attendee)->for(Event::factory()->create(['title' => 'Oslo Ports Summit', 'type' => 'summit', 'city' => 'Oslo']))->create();
        Registration::factory()->for($this->attendee)->checkedIn()->for(Event::factory()->ended()->create(['title' => 'Past Customs Workshop', 'type' => 'workshop']))->create();
        Registration::factory()->for($this->attendee)->cancelled()->for(Event::factory()->create(['title' => 'Dropped Logistics Expo', 'type' => 'expo']))->create();
    }

    public function test_upcoming_passes_show_by_default_in_the_filter_bar_with_counts(): void
    {
        $this->actingAs($this->attendee)->get(route('registrations.index'))
            ->assertOk()
            ->assertSeeInOrder(['<form class="toolbar"', 'class="toolbar-search"', 'aria-label="Show"', 'Upcoming <em>2</em>', 'Past <em>1</em>', 'Cancelled <em>1</em>', 'All <em>4</em>', 'name="type"', 'class="ticket-grid"'], false)
            ->assertSee('Lisbon Trade Expo')
            ->assertSee('Oslo Ports Summit')
            ->assertDontSee('Past Customs Workshop')
            ->assertDontSee('Dropped Logistics Expo');
    }

    public function test_each_group_shows_its_own_passes_and_actions(): void
    {
        $this->actingAs($this->attendee)->get(route('registrations.index', ['show' => 'past']))
            ->assertOk()
            ->assertSee('Past Customs Workshop')
            ->assertSee('Certificate')
            ->assertDontSee('Lisbon Trade Expo');

        $this->actingAs($this->attendee)->get(route('registrations.index', ['show' => 'cancelled']))
            ->assertOk()
            ->assertSee('Dropped Logistics Expo')
            ->assertSee('Register again')
            ->assertDontSee('Oslo Ports Summit');

        $this->actingAs($this->attendee)->get(route('registrations.index', ['show' => 'all']))
            ->assertOk()
            ->assertSeeInOrder(['Lisbon Trade Expo', 'Past Customs Workshop', 'Dropped Logistics Expo']);
    }

    public function test_search_and_type_narrow_the_passes(): void
    {
        $reference = Registration::whereHas('event', fn ($q) => $q->where('title', 'Oslo Ports Summit'))->value('reference_code');

        $this->actingAs($this->attendee)->get(route('registrations.index', ['q' => 'lisbon']))
            ->assertSee('Lisbon Trade Expo')
            ->assertDontSee('Oslo Ports Summit')
            ->assertSee('Upcoming <em>1</em>', false);

        $this->actingAs($this->attendee)->get(route('registrations.index', ['q' => strtolower($reference)]))
            ->assertSee('Oslo Ports Summit')
            ->assertDontSee('Lisbon Trade Expo');

        $this->actingAs($this->attendee)->get(route('registrations.index', ['type' => 'summit', 'show' => 'all']))
            ->assertSee('Oslo Ports Summit')
            ->assertDontSee('Lisbon Trade Expo')
            ->assertDontSee('Dropped Logistics Expo')
            ->assertSee('aria-label="1 in use"', false);
    }

    public function test_unknown_filter_values_fall_back_to_upcoming(): void
    {
        $this->actingAs($this->attendee)->get(route('registrations.index', ['show' => 'everything', 'type' => 'gala']))
            ->assertOk()
            ->assertSee('Lisbon Trade Expo')
            ->assertSee('Oslo Ports Summit')
            ->assertDontSee('Past Customs Workshop');
    }

    public function test_attendees_only_see_their_own_passes(): void
    {
        $this->actingAs(User::factory()->create())->get(route('registrations.index', ['show' => 'all']))
            ->assertOk()
            ->assertDontSee('Lisbon Trade Expo')
            ->assertSee('You have not registered for any events yet.');
    }
}
