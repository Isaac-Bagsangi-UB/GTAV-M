<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventPeopleTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_page_shows_organizer_and_speakers_to_everyone_and_staff_only_to_its_managers(): void
    {
        $chapter = Chapter::factory()->create();
        $organizer = User::factory()->chapterManager($chapter)->create();
        $speaker = User::factory()->speaker()->create();
        $staffMember = User::factory()->gateStaff($chapter)->create();
        $event = Event::factory()->for($chapter)->create(['created_by' => $organizer->id]);
        $event->speakers()->attach($speaker->id, ['topic' => 'Building resilient freight networks']);
        $event->staff()->attach($staffMember->id, ['assigned_by' => $organizer->id]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Organizer')
            ->assertSee($organizer->name)
            ->assertSee('Speakers')
            ->assertSee($speaker->name)
            ->assertSee('Building resilient freight networks')
            ->assertDontSee('Event staff')
            ->assertDontSee($staffMember->name);

        $this->actingAs($organizer)->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Event staff')
            ->assertSee($staffMember->name);
    }
}
