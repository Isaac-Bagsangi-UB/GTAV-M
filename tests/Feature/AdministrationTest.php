<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdministrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_chapter_with_staff_or_events_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $withStaff = Chapter::factory()->create();
        User::factory()->gateStaff($withStaff)->create();
        $withEvents = Chapter::factory()->has(Event::factory())->create();
        $empty = Chapter::factory()->create();

        $this->actingAs($admin)->delete(route('admin.chapters.destroy', $withStaff))->assertSessionHas('error');
        $this->actingAs($admin)->delete(route('admin.chapters.destroy', $withEvents))->assertSessionHas('error');
        $this->actingAs($admin)->delete(route('admin.chapters.destroy', $empty))->assertSessionHas('success');

        $this->assertModelExists($withStaff);
        $this->assertModelExists($withEvents);
        $this->assertModelMissing($empty);
    }

    public function test_an_event_with_confirmed_registrations_cannot_be_deleted(): void
    {
        $registration = Registration::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('manage.events.destroy', $registration->event))
            ->assertSessionHas('error');

        $this->assertModelExists($registration->event);
    }

    public function test_capacity_cannot_be_lowered_below_tickets_already_sold(): void
    {
        $event = Event::factory()->capacity(10)->create();
        Registration::factory()->count(3)->for($event)->create();

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('manage.events.update', $event), [
                'chapter_id' => $event->chapter_id,
                'title' => $event->title,
                'type' => $event->type,
                'venue' => $event->venue,
                'starts_at' => $event->starts_at->format('Y-m-d\TH:i'),
                'ends_at' => $event->ends_at->format('Y-m-d\TH:i'),
                'registration_opens_at' => $event->registration_opens_at->format('Y-m-d\TH:i'),
                'registration_closes_at' => $event->registration_closes_at->format('Y-m-d\TH:i'),
                'capacity' => 2,
                'ticket_price' => 150,
                'status' => 'published',
            ])
            ->assertSessionHasErrors('capacity');

        $this->assertSame(10, $event->fresh()->capacity);
    }

    public function test_administrators_cannot_remove_their_own_administrator_role(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put(route('admin.users.update', $admin), [
            'first_name' => $admin->first_name,
            'last_name' => $admin->last_name,
            'email' => $admin->email,
            'role' => User::ROLE_ATTENDEE,
        ])->assertSessionHas('error');

        $this->assertSame(User::ROLE_ADMIN, $admin->fresh()->role);
    }

    public function test_administrators_can_create_and_search_users_by_first_and_last_name(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'first_name' => 'Elena',
            'last_name' => 'Marquez',
            'email' => 'elena@example.com',
            'role' => User::ROLE_ATTENDEE,
        ])->assertRedirectToRoute('admin.users.index');

        $user = User::where('email', 'elena@example.com')->sole();
        $this->assertSame('Elena Marquez', $user->name);

        $this->actingAs($admin)->get(route('admin.users.index', ['q' => 'Elena Marquez']))
            ->assertOk()
            ->assertSee('Elena Marquez');
    }

    public function test_materials_are_stored_privately_and_executable_files_are_rejected(): void
    {
        Storage::fake('local');
        $event = Event::factory()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs($manager)->post(route('materials.store', $event), [
            'title' => 'Slides',
            'file' => UploadedFile::fake()->create('slides.pdf', 120, 'application/pdf'),
        ])->assertSessionHas('success');

        $this->actingAs($manager)->post(route('materials.store', $event), [
            'title' => 'Script',
            'file' => UploadedFile::fake()->create('shell.php', 1, 'application/x-php'),
        ])->assertSessionHasErrors('file');

        $material = $event->materials()->sole();
        Storage::disk('local')->assertExists($material->path);

        $this->actingAs(User::factory()->create())->get(route('materials.download', $material))->assertForbidden();
        $registered = Registration::factory()->for($event)->create();
        $this->actingAs($registered->user)->get(route('materials.download', $material))->assertOk();
    }

    public function test_the_participation_matrix_shows_compact_columns_and_icon_marks(): void
    {
        $chapter = Chapter::factory()->create(['code' => 'NAS']);
        $events = Event::factory()->count(2)->for($chapter)->create();
        $person = User::factory()->create(['first_name' => 'Nina', 'last_name' => 'Larsen']);
        Registration::factory()->for($person)->for($events[0])->checkedIn()->create();
        Registration::factory()->for($person)->for($events[1])->create();

        $this->actingAs(User::factory()->admin()->create())->get(route('admin.matrix', ['chapter' => $chapter->id]))
            ->assertOk()
            ->assertSeeInOrder(['class="matrix-summary"', 'Multi-event', 'class="matrix-legend"', 'mark mark-registered', 'mark mark-attended'], false)
            ->assertSeeInOrder(['class="event-col-date"', 'class="event-col-title"', $events[0]->title], false)
            ->assertSeeInOrder(['Nina Larsen', 'class="matrix-count"', '2'], false)
            ->assertSee('<span class="sr-only">Checked in</span>', false)
            ->assertDontSee('&#10003;', false);
    }

    public function test_removing_a_speaker_or_a_file_asks_for_confirmation_first(): void
    {
        $event = Event::factory()->create();
        $speaker = User::factory()->speaker()->create(['first_name' => 'Rosa', 'last_name' => 'Lind']);
        $event->speakers()->attach($speaker, ['topic' => 'Ports']);
        $event->materials()->create(['uploaded_by' => $speaker->id, 'title' => 'Slides', 'path' => 'materials/x.pdf', 'original_name' => 'x.pdf', 'size' => 10]);

        $this->actingAs(User::factory()->chapterManager($event->chapter)->create())
            ->get(route('manage.events.show', $event))
            ->assertOk()
            ->assertSee('data-confirm="Remove Rosa Lind from this event?" data-confirm-action="Remove speaker"', false)
            ->assertSee('data-confirm-action="Remove file"', false);
    }
}
