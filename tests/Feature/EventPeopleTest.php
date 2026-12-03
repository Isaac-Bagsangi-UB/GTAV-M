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

    public function test_event_page_shows_organizer_speakers_and_assigned_staff(): void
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
            ->assertSee('Event staff')
            ->assertSee($staffMember->name);
    }
}
