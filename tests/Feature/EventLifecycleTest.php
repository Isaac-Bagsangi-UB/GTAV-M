<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\EventCancelled;
use App\Notifications\EventScheduleChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EventLifecycleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The edit form as the browser submits it, with optional changes.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function form(Event $event, array $changes = []): array
    {
        return $changes + [
            'chapter_id' => $event->chapter_id,
            'title' => $event->title,
            'type' => $event->type,
            'description' => $event->description,
            'venue' => $event->venue,
            'city' => $event->city,
            'starts_at' => $event->starts_at->format('Y-m-d\TH:i'),
            'ends_at' => $event->ends_at->format('Y-m-d\TH:i'),
            'registration_opens_at' => $event->registration_opens_at->format('Y-m-d\TH:i'),
            'registration_closes_at' => $event->registration_closes_at->format('Y-m-d\TH:i'),
            'capacity' => $event->capacity,
            'ticket_price' => $event->ticket_price,
        ];
    }

    private function lifecycle(User $user, Event $event, string $action, array $data = []): TestResponse
    {
        return $this->actingAs($user)->post(route('manage.events.lifecycle', [$event, $action]), $data);
    }

    public function test_new_events_start_as_drafts_whatever_the_form_says(): void
    {
        $admin = User::factory()->admin()->create();
        $chapter = Chapter::factory()->create();
        $draft = Event::factory()->for($chapter)->make();

        $this->actingAs($admin)->post(route('manage.events.store'), $this->form($draft, ['status' => 'published']))
            ->assertRedirect();

        $this->assertSame('draft', Event::where('title', $draft->title)->sole()->status);
    }

    public function test_an_incomplete_draft_cannot_be_published(): void
    {
        $event = Event::factory()->draft()->create(['description' => null, 'city' => null]);
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->lifecycle($manager, $event, 'publish')->assertSessionHas('error', 'Complete the publishing checklist first.');

        $this->assertSame('draft', $event->fresh()->status);
        $this->actingAs($manager)->get(route('manage.events.show', $event))
            ->assertSee('Add a description so attendees know what to expect.')
            ->assertSee('Add the city as well as the venue.');
    }

    public function test_a_complete_draft_is_published_and_the_publication_is_recorded(): void
    {
        $event = Event::factory()->draft()->registrationNotOpen()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->lifecycle($manager, $event, 'publish')->assertSessionHas('success');

        $event->refresh();
        $this->assertSame('published', $event->status);
        $this->assertNotNull($event->published_at);
        $this->assertSame('opens_soon', $event->phase());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'event.published', 'subject_id' => $event->id, 'user_id' => $manager->id]);
    }

    public function test_registration_opens_and_closes_on_schedule_and_each_change_is_logged_automatically(): void
    {
        $event = Event::factory()->registrationNotOpen()->create();
        $this->artisan('events:sync-phases')->assertSuccessful();
        $this->assertSame('opens_soon', $event->fresh()->recorded_phase);

        $this->actingAs(User::factory()->create())->post(route('registrations.store', $event))->assertSessionHas('error');
        $this->assertSame(0, $event->registrations()->count());

        $this->travelTo($event->registration_opens_at->copy()->addMinute());
        $this->artisan('events:sync-phases');
        $this->assertSame('registration_open', $event->fresh()->recorded_phase);

        $this->travelTo($event->registration_closes_at->copy()->addMinute());
        $this->artisan('events:sync-phases');
        $this->assertSame('registration_closed', $event->fresh()->recorded_phase);

        $entries = AuditLog::where('action', 'event.phase_changed')->orderBy('id')->get();
        $this->assertSame(['registration_open', 'registration_closed'], $entries->pluck('new_values.phase')->all());
        $this->assertNull($entries->first()->user_id);
    }

    public function test_taking_the_last_seat_closes_registration_and_the_next_person_is_turned_away(): void
    {
        $event = Event::factory()->capacity(1)->create(['ticket_price' => 0]);
        [$first, $second] = User::factory()->count(2)->create();

        $this->actingAs($first)->post(route('registrations.store', $event))->assertSessionHasNoErrors();
        $this->actingAs($second)->post(route('registrations.store', $event))
            ->assertSessionHas('error', 'This event has reached its maximum capacity of 1.');

        $this->assertSame(1, $event->confirmedRegistrations()->count());
        $this->assertSame('registration_closed', $event->fresh()->recorded_phase);
        $this->assertStringContainsString('all 1 seats are taken', AuditLog::where('action', 'event.phase_changed')->sole()->description);
    }

    public function test_a_new_price_applies_only_to_new_registrations(): void
    {
        $event = Event::factory()->create(['ticket_price' => 150]);
        $early = Registration::factory()->for($event)->create(['amount_paid' => 150]);
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs($manager)->put(route('manage.events.update', $event), $this->form($event, ['ticket_price' => 200]))
            ->assertSessionHasNoErrors();
        $late = User::factory()->create();
        $this->actingAs($late)->post(route('registrations.store', $event), ['payment_method' => 'company_invoice', 'payment_reference' => 'PO-88120']);

        $this->assertSame('150.00', $early->fresh()->amount_paid);
        $this->assertSame('200.00', $event->registrations()->where('user_id', $late->id)->sole()->amount_paid);
        $this->assertStringContainsString('existing registrations keep the $150.00 they paid', AuditLog::where('action', 'event.updated')->sole()->description);
    }

    public function test_moving_the_date_of_an_event_with_ticket_holders_needs_confirmation_and_tells_them(): void
    {
        Notification::fake();
        $event = Event::factory()->create();
        $holder = Registration::factory()->for($event)->create()->user;
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $moved = $this->form($event, [
            'starts_at' => $event->starts_at->addDay()->format('Y-m-d\TH:i'),
            'ends_at' => $event->ends_at->addDay()->format('Y-m-d\TH:i'),
        ]);

        $this->actingAs($manager)->put(route('manage.events.update', $event), $moved)->assertSessionHasErrors('notify_registrants');
        $this->assertTrue($event->fresh()->starts_at->equalTo($event->starts_at));
        Notification::assertNothingSent();

        $this->actingAs($manager)->put(route('manage.events.update', $event), $moved + ['notify_registrants' => '1'])
            ->assertSessionHasNoErrors();

        $this->assertTrue($event->fresh()->starts_at->equalTo($event->starts_at->addDay()));
        Notification::assertSentTo($holder, EventScheduleChanged::class, fn ($notification) => array_key_exists('Starts', $notification->changes));
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'event.registrants_notified', 'subject_id' => $event->id]);
    }

    public function test_major_details_are_locked_while_the_event_is_under_way(): void
    {
        $event = Event::factory()->happeningNow()->create(['venue' => 'Hall A', 'capacity' => 50]);
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs($manager)->put(route('manage.events.update', $event), $this->form($event, [
            'venue' => 'Hall B',
            'capacity' => 500,
            'description' => 'Doors moved to the north entrance.',
        ]))->assertSessionHasNoErrors();

        $event->refresh();
        $this->assertSame(['Hall A', 50, 'Doors moved to the north entrance.'], [$event->venue, $event->capacity, $event->description]);
    }

    public function test_a_completed_event_cannot_be_edited(): void
    {
        $event = Event::factory()->ended()->create(['title' => 'Spring Expo']);
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs($manager)->get(route('manage.events.edit', $event))->assertRedirectToRoute('manage.events.show', $event);
        $this->actingAs($manager)->put(route('manage.events.update', $event), $this->form($event, ['title' => 'Renamed']))
            ->assertSessionHas('error');

        $this->assertSame('Spring Expo', $event->fresh()->title);
    }

    public function test_managers_cannot_change_the_lifecycle_of_another_chapters_event(): void
    {
        $event = Event::factory()->draft()->create();
        $outsider = User::factory()->chapterManager(Chapter::factory()->create())->create();

        $this->lifecycle($outsider, $event, 'publish')->assertForbidden();
        $this->lifecycle($outsider, $event, 'cancel', ['cancellation_reason' => 'Not our event, but trying anyway.'])->assertForbidden();

        $this->assertSame('draft', $event->fresh()->status);
    }

    public function test_cancelling_needs_a_reason_keeps_every_record_and_notifies_the_people_involved(): void
    {
        Notification::fake();
        $event = Event::factory()->create();
        $registration = Registration::factory()->for($event)->create();
        $speaker = User::factory()->speaker()->create();
        $event->speakers()->attach($speaker);
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->lifecycle($manager, $event, 'cancel')->assertSessionHasErrors('cancellation_reason');
        $this->assertSame('published', $event->fresh()->status);

        $this->lifecycle($manager, $event, 'cancel', ['cancellation_reason' => 'The venue is closed for repairs.'])->assertSessionHas('success');

        $event->refresh();
        $this->assertSame(['cancelled', 'The venue is closed for repairs.', $manager->id], [$event->status, $event->cancellation_reason, $event->cancelled_by]);
        $this->assertSame(Registration::CONFIRMED, $registration->fresh()->status);
        Notification::assertSentTo([$registration->user, $speaker], EventCancelled::class);
        $this->assertStringContainsString('The venue is closed for repairs.', AuditLog::where('action', 'event.cancelled')->sole()->description);
    }

    public function test_the_gate_refuses_tickets_for_a_cancelled_event(): void
    {
        $event = Event::factory()->happeningNow()->cancelled()->create();
        $registration = Registration::factory()->for($event)->create();
        $staff = User::factory()->gateStaffAt($event)->create();

        $this->actingAs($staff)->postJson(route('gate.scan'), ['event_id' => $event->id, 'code' => $registration->reference_code])
            ->assertJson(['authorized' => false, 'result' => 'cancelled']);

        $this->assertNull($registration->fresh()->checked_in_at);
    }

    public function test_only_completed_or_cancelled_events_are_archived_and_archiving_makes_them_read_only(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $upcoming = Event::factory()->create();
        $completed = Event::factory()->ended()->create(['title' => 'Past Summit']);

        $this->lifecycle($admin, $upcoming, 'archive')->assertSessionHas('error', 'Only completed or cancelled events can be archived.');
        $this->lifecycle($admin, $completed, 'archive')->assertSessionHas('success');

        $this->assertNotNull($completed->fresh()->archived_at);
        $this->actingAs($admin)->post(route('materials.store', $completed), [
            'title' => 'Slides',
            'file' => UploadedFile::fake()->create('slides.pdf', 10, 'application/pdf'),
        ])->assertSessionHas('error', 'This event is archived and read-only.');
        $this->actingAs($admin)->get(route('manage.events.index'))->assertDontSee('Past Summit');
        $this->actingAs($admin)->get(route('manage.events.index', ['phase' => 'archived']))->assertSee('Past Summit');
    }

    public function test_chapter_managers_cannot_archive_unpublish_or_delete(): void
    {
        $event = Event::factory()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->lifecycle($manager, $event, 'unpublish')->assertSessionHas('error', 'Only administrators can unpublish an event.');
        $this->actingAs($manager)->delete(route('manage.events.destroy', $event))->assertSessionHas('error', 'Only administrators can delete events.');

        $this->assertSame('published', $event->fresh()->status);
    }

    public function test_unpublishing_hides_the_event_but_keeps_its_tickets(): void
    {
        $event = Event::factory()->create(['title' => 'Harbor Expo']);
        $registration = Registration::factory()->for($event)->create();

        $this->lifecycle(User::factory()->admin()->create(), $event, 'unpublish')->assertSessionHas('success');

        $this->assertSame('unpublished', $event->fresh()->status);
        $this->get(route('events.index'))->assertDontSee('Harbor Expo');
        $this->assertSame(Registration::CONFIRMED, $registration->fresh()->status);
        $this->actingAs($registration->user)->get(route('events.show', $event))->assertOk();
    }

    public function test_only_a_draft_with_nothing_attached_can_be_deleted_and_refusals_are_logged(): void
    {
        $admin = User::factory()->admin()->create();
        $published = Event::factory()->create();
        $draftWithRecords = Event::factory()->draft()->create();
        Registration::factory()->for($draftWithRecords)->cancelled()->create();
        $cleanDraft = Event::factory()->draft()->create();

        $this->actingAs($admin)->delete(route('manage.events.destroy', $published))->assertSessionHas('error');
        $this->actingAs($admin)->delete(route('manage.events.destroy', $draftWithRecords))
            ->assertSessionHas('error', 'It has 1 registration (including cancelled ones), which are kept as financial records.');
        $this->actingAs($admin)->delete(route('manage.events.destroy', $cleanDraft))->assertRedirectToRoute('manage.events.index');

        $this->assertModelExists($published);
        $this->assertModelExists($draftWithRecords);
        $this->assertModelMissing($cleanDraft);
        $this->assertSame(2, AuditLog::where('action', 'event.delete_refused')->where('status', AuditLog::FAILED)->count());
    }

    public function test_registration_can_be_closed_early_and_reopened_before_the_cutoff(): void
    {
        $event = Event::factory()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->lifecycle($manager, $event, 'close_registration')->assertSessionHas('success');
        $this->assertSame('registration_closed', $event->fresh()->phase());
        $this->actingAs(User::factory()->create())->post(route('registrations.store', $event))->assertSessionHas('error');

        $this->lifecycle($manager, $event, 'reopen_registration')->assertSessionHas('success');
        $this->assertSame('registration_open', $event->fresh()->phase());
    }

    public function test_the_edit_form_disables_locked_fields_and_says_why(): void
    {
        $event = Event::factory()->create();
        Registration::factory()->for($event)->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('manage.events.create'))->assertOk()->assertSee('Create draft');
        $this->actingAs($admin)->get(route('manage.events.edit', $event))
            ->assertOk()
            ->assertSee('name="chapter_id" required disabled', false)
            ->assertSee('Locked once people have registered')
            ->assertSee('name="notify_registrants"', false)
            ->assertDontSee('name="status"', false);
    }

    public function test_the_stage_filter_matches_the_stage_shown_for_every_event(): void
    {
        Event::factory()->draft()->create();
        Event::factory()->unpublished()->create();
        Event::factory()->registrationNotOpen()->create();
        Event::factory()->create();
        Event::factory()->registrationClosed()->create();
        Event::factory()->capacity(1)->has(Registration::factory())->create();
        Event::factory()->happeningNow()->create();
        Event::factory()->ended()->create();
        Event::factory()->cancelled()->create();
        Event::factory()->archived()->create();

        $expected = Event::all()->groupBy(fn (Event $event) => $event->phase())->map->modelKeys();

        foreach (array_keys(Event::PHASES) as $phase) {
            $this->assertEqualsCanonicalizing($expected->get($phase, []), Event::inPhase($phase)->pluck('id')->all(), "Stage {$phase}");
        }
        $this->assertCount(9, $expected);
    }
}
