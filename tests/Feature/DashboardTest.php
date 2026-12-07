<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Chapter $europe;

    private Chapter $asia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->europe = Chapter::factory()->create(['name' => 'Europe']);
        $this->asia = Chapter::factory()->create(['name' => 'East Asia']);

        $lisbon = Event::factory()->for($this->europe)->create(['title' => 'Lisbon Trade Expo', 'type' => 'expo', 'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(11)]);
        $tokyo = Event::factory()->for($this->asia)->create(['title' => 'Tokyo Ports Summit', 'type' => 'summit', 'starts_at' => now()->addDays(20), 'ends_at' => now()->addDays(21)]);

        Registration::factory()->count(3)->for($lisbon)->create(['amount_paid' => 100]);
        Registration::factory()->for($tokyo)->checkedIn()->create(['amount_paid' => 50]);
    }

    public function test_administrators_see_headline_figures_overview_and_every_chapter(): void
    {
        $admin = User::factory()->admin()->create(['first_name' => 'Amara']);
        AuditLog::record('event.updated', 'Event updated: Lisbon Trade Expo', $admin);

        $this->actingAs($admin)->get(route('manage.dashboard'))
            ->assertOk()
            ->assertSee('Welcome back, <span>Amara</span>', false)
            ->assertSeeInOrder(['Total events', '2', 'Registrations', '4', 'Ticket revenue', '$350', 'Checked in', '1'])
            ->assertSee('class="db-chart"', false)
            ->assertSeeInOrder(['Upcoming events', 'Lisbon Trade Expo', 'Tokyo Ports Summit'])
            ->assertSeeInOrder(['Registrations by chapter', 'Europe', '3', 'East Asia', '1'])
            ->assertSeeInOrder(['Quick actions', 'Create event', 'Generate reports', 'Participation'])
            ->assertSeeInOrder(['Recent activity', 'Event updated: Lisbon Trade Expo'])
            ->assertSee('All events and sub-events');
    }

    public function test_chapter_managers_only_see_their_own_chapter(): void
    {
        $manager = User::factory()->chapterManager($this->europe)->create();

        $this->actingAs($manager)->get(route('manage.dashboard'))
            ->assertOk()
            ->assertSee('across Europe today')
            ->assertSee('Lisbon Trade Expo')
            ->assertDontSee('Tokyo Ports Summit')
            ->assertSeeInOrder(['Registrations by event type', 'Regional Expo', '3'])
            ->assertDontSee('id="db-chapter"', false);
    }

    public function test_the_overview_period_can_be_widened_to_a_year(): void
    {
        $response = $this->actingAs(User::factory()->admin()->create())->get(route('manage.dashboard', ['months' => 12]))->assertOk();

        $this->assertSame(12, substr_count($response->getContent(), 'class="db-dot db-dot-reg"'));
        $response->assertSee('<option value="12" selected>Last 12 months</option>', false);
    }
}
