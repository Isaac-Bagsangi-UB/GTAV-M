<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EventVisibilityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * One chapter with an event in every visibility state.
     *
     * @return array<string, Event>
     */
    private function eventsInEveryState(?Chapter $chapter = null): array
    {
        $chapter ??= Chapter::factory()->create();

        return [
            'published' => Event::factory()->for($chapter)->create(['title' => 'Published Port Expo']),
            'draft' => Event::factory()->for($chapter)->draft()->create(['title' => 'Draft Customs Summit']),
            'unpublished' => Event::factory()->for($chapter)->unpublished()->create(['title' => 'Unpublished Freight Forum']),
            'cancelled' => Event::factory()->for($chapter)->cancelled()->create(['title' => 'Cancelled Cargo Workshop']),
            'archived' => Event::factory()->for($chapter)->archived()->create(['title' => 'Archived Logistics Expo']),
        ];
    }

    public function test_guests_browse_public_events_and_announced_cancellations_only(): void
    {
        $this->eventsInEveryState();

        $this->get(route('events.index'))
            ->assertOk()
            ->assertSee('Published Port Expo')
            ->assertSee('Cancelled Cargo Workshop')
            ->assertDontSee('Draft Customs Summit')
            ->assertDontSee('Unpublished Freight Forum')
            ->assertDontSee('Archived Logistics Expo');
    }

    public function test_search_filters_and_the_open_filter_never_reveal_hidden_events(): void
    {
        $events = $this->eventsInEveryState();

        foreach (['Draft', 'Unpublished', 'Archived', 'Customs'] as $term) {
            $this->get(route('events.index', ['q' => $term, 'chapter' => $events['draft']->chapter_id, 'when' => 'past']))
                ->assertDontSee('Draft Customs Summit')
                ->assertDontSee('Unpublished Freight Forum')
                ->assertDontSee('Archived Logistics Expo');
        }
        $this->get(route('events.index', ['open' => 1]))
            ->assertSee('Published Port Expo')
            ->assertDontSee('Cancelled Cargo Workshop');
    }

    public function test_hidden_events_answer_direct_links_with_not_found(): void
    {
        $events = $this->eventsInEveryState();

        $this->get(route('events.show', $events['published']))->assertOk();
        $this->get(route('events.show', $events['cancelled']))->assertOk()->assertSee('This event was cancelled.');
        foreach (['draft', 'unpublished', 'archived'] as $state) {
            $this->get(route('events.show', $events[$state]))->assertNotFound();
            $this->get(route('events.cover', $events[$state]))->assertNotFound();
        }
    }

    public function test_finished_events_appear_under_past_events_only_while_public_history_is_on(): void
    {
        Event::factory()->ended()->create(['title' => 'Last Month Summit']);
        Event::factory()->archived()->create(['title' => 'Archived Old Summit']);

        $this->get(route('events.index'))->assertDontSee('Last Month Summit');
        $this->get(route('events.index', ['when' => 'past']))
            ->assertSee('Last Month Summit')
            ->assertDontSee('Archived Old Summit');

        config(['events.public_history_days' => 0]);
        $this->get(route('events.index', ['when' => 'past']))->assertDontSee('Last Month Summit');
    }

    public function test_the_public_api_lists_and_returns_only_what_a_guest_may_see(): void
    {
        $events = $this->eventsInEveryState();

        $titles = collect($this->getJson('/api/v1/events')->assertOk()->json('data'))->pluck('title');
        $this->assertEqualsCanonicalizing(['Published Port Expo', 'Cancelled Cargo Workshop'], $titles->all());

        foreach (['draft', 'unpublished', 'archived'] as $state) {
            $this->getJson('/api/v1/events/'.$events[$state]->id)->assertNotFound();
        }
        $this->getJson('/api/v1/events/'.$events['cancelled']->id)
            ->assertOk()
            ->assertJsonPath('data.lifecycle', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'The venue is closed for repairs.');
    }

    public function test_a_manager_token_opens_their_own_drafts_in_the_api_but_not_another_chapters(): void
    {
        $own = $this->eventsInEveryState();
        $other = Event::factory()->draft()->create();
        Sanctum::actingAs(User::factory()->chapterManager($own['draft']->chapter)->create());

        $this->getJson('/api/v1/events/'.$own['draft']->id)->assertOk();
        $this->getJson('/api/v1/events/'.$other->id)->assertNotFound();
    }

    public function test_administrators_see_every_event_in_every_state(): void
    {
        $events = $this->eventsInEveryState();
        $admin = User::factory()->admin()->create();

        foreach ($events as $event) {
            $this->actingAs($admin)->get(route('events.show', $event))->assertOk();
            $this->actingAs($admin)->get(route('manage.events.show', $event))->assertOk();
        }
    }

    public function test_chapter_managers_see_only_their_own_chapters_private_events(): void
    {
        $own = $this->eventsInEveryState();
        $otherDraft = Event::factory()->draft()->create(['title' => 'Other Chapter Draft']);
        $manager = User::factory()->chapterManager($own['draft']->chapter)->create();

        $this->actingAs($manager)->get(route('events.show', $own['draft']))->assertOk();
        $this->actingAs($manager)->get(route('events.show', $otherDraft))->assertNotFound();
        $this->actingAs($manager)->get(route('manage.events.show', $otherDraft))->assertForbidden();
        $this->actingAs($manager)->get(route('manage.events.index', ['chapter' => $otherDraft->chapter_id, 'phase' => 'draft']))
            ->assertSee('Draft Customs Summit')
            ->assertDontSee('Other Chapter Draft');
        $this->actingAs($manager)->get(route('manage.dashboard', ['chapter' => $otherDraft->chapter_id]))
            ->assertOk()
            ->assertDontSee('Other Chapter Draft');
    }

    public function test_attendees_reach_hidden_events_only_through_their_own_registrations(): void
    {
        $events = $this->eventsInEveryState();
        $attendee = User::factory()->create();
        Registration::factory()->for($attendee)->for($events['unpublished'])->create();
        $someoneElses = Registration::factory()->for($events['published'])->create();

        $this->actingAs($attendee)->get(route('events.show', $events['unpublished']))->assertOk();
        $this->actingAs($attendee)->get(route('events.show', $events['draft']))->assertNotFound();
        $this->actingAs($attendee)->get(route('registrations.pass', $someoneElses))->assertForbidden();
    }

    public function test_speakers_reach_hidden_events_only_when_assigned_to_them(): void
    {
        $events = $this->eventsInEveryState();
        $speaker = User::factory()->speaker()->create();
        $events['draft']->speakers()->attach($speaker);

        $this->actingAs($speaker)->get(route('events.show', $events['draft']))->assertOk();
        $this->actingAs($speaker)->get(route('events.show', $events['unpublished']))->assertNotFound();
    }

    public function test_gate_staff_work_only_at_events_they_are_assigned_to(): void
    {
        $assigned = Event::factory()->happeningNow()->create(['title' => 'Assigned Gate Expo']);
        $sameChapter = Event::factory()->happeningNow()->for($assigned->chapter)->create(['title' => 'Unassigned Gate Expo']);
        $staff = User::factory()->gateStaffAt($assigned)->create();

        $this->actingAs($staff)->get(route('gate.scanner'))
            ->assertOk()
            ->assertSee('Assigned Gate Expo')
            ->assertDontSee('Unassigned Gate Expo');
        $this->actingAs($staff)->postJson(route('gate.scan'), ['event_id' => $sameChapter->id, 'code' => 'EX-ANYTHING'])->assertForbidden();

        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/events/'.$assigned->id.'/attendance')->assertOk();
        $this->getJson('/api/v1/events/'.$sameChapter->id.'/attendance')->assertForbidden();
    }

    public function test_managers_assign_only_their_chapters_gate_staff_and_removal_revokes_scanning(): void
    {
        $event = Event::factory()->happeningNow()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $staff = User::factory()->gateStaff($event->chapter)->create();
        $outsider = User::factory()->gateStaff(Chapter::factory()->create())->create();

        $this->actingAs($manager)->post(route('manage.events.staff.store', $event), ['staff_id' => $outsider->id])->assertSessionHasErrors('staff_id');
        $this->actingAs($manager)->post(route('manage.events.staff.store', $event), ['staff_id' => $staff->id])->assertSessionHas('success');
        $this->actingAs($staff)->postJson(route('gate.scan'), ['event_id' => $event->id, 'code' => 'EX-ANYTHING'])->assertOk()->assertJson(['result' => 'invalid']);

        $this->actingAs($manager)->delete(route('manage.events.staff.destroy', [$event, $staff]))->assertSessionHas('success');
        $this->actingAs($staff)->postJson(route('gate.scan'), ['event_id' => $event->id, 'code' => 'EX-ANYTHING'])->assertForbidden();
    }
}
