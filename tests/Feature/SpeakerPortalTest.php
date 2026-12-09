<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Material;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\MaterialReviewed;
use App\Notifications\MaterialSubmitted;
use App\Notifications\SpeakerMaterialsDue;
use App\Notifications\SpeakerSessionChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SpeakerPortalTest extends TestCase
{
    use RefreshDatabase;

    private User $speaker;

    private Event $upcoming;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->speaker = User::factory()->speaker()->create(['first_name' => 'Jenny', 'last_name' => 'Asas']);
        $this->upcoming = Event::factory()->create(['title' => 'Houston Supply Chain Expo', 'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(11)]);
        $this->upcoming->speakers()->attach($this->speaker, [
            'topic' => 'Supply chain innovation',
            'session_starts_at' => now()->addDays(10)->setTime(10, 0),
            'session_ends_at' => now()->addDays(10)->setTime(11, 0),
            'room' => 'Main Hall',
            'instructions' => 'Arrive 30 minutes early for the sound check.',
        ]);
    }

    private function upload(Event $event, string $name = 'slides.pdf'): TestResponse
    {
        return $this->actingAs($this->speaker)->post(route('materials.store', $event), [
            'title' => 'Presentation slides',
            'file' => UploadedFile::fake()->create($name, 200, 'application/pdf'),
        ]);
    }

    public function test_the_dashboard_counts_real_assignments_and_features_the_next_session(): void
    {
        Event::factory()->cancelled()->create(['title' => 'Called Off Forum'])->speakers()->attach($this->speaker);
        Event::factory()->ended()->create(['title' => 'Last Year Summit'])->speakers()->attach($this->speaker);
        Event::factory()->create(['title' => 'Only Invited Expo'])->speakerInvitations()->attach($this->speaker, ['status' => Event::SPEAKER_INVITED]);

        $this->actingAs($this->speaker)->get('/dashboard')->assertRedirectToRoute('speaker.dashboard');
        $this->actingAs($this->speaker)->get(route('speaker.dashboard'))
            ->assertOk()
            ->assertSee('Welcome back, Jenny!')
            // Assigned: upcoming + past (cancelled excluded); sessions: upcoming only; one certificate (the past event).
            ->assertSeeInOrder(['Assigned events', '2', 'Speaking sessions', '1', 'Submitted materials', '0', 'Certificates', '1'])
            ->assertSeeInOrder(['Your next speaking engagement', 'Houston Supply Chain Expo', 'Main Hall', 'Supply chain innovation', 'Arrive 30 minutes early'])
            ->assertSee('Invitation to speak at Only Invited Expo', false);
    }

    public function test_the_menu_is_the_speaker_portal_without_browsing_booking_or_payments(): void
    {
        $menu = str($this->actingAs($this->speaker)->get(route('speaker.dashboard'))->getContent())->between('aria-label="Main"', '</nav>');

        foreach (['Dashboard', 'My assigned events', 'My sessions', 'Workshop materials', 'My certificates', 'Notifications', 'My profile'] as $item) {
            $this->assertStringContainsString($item, (string) $menu);
        }
        foreach (['Browse events', 'My registrations', 'My tickets', 'Payments'] as $item) {
            $this->assertStringNotContainsString($item, (string) $menu);
        }
    }

    public function test_speakers_cannot_book_seats_pay_or_reach_management(): void
    {
        $this->actingAs($this->speaker)->post(route('registrations.store', $this->upcoming))->assertForbidden();
        $this->actingAs($this->speaker)->get(route('registrations.index'))->assertForbidden();
        $this->actingAs($this->speaker)->get(route('manage.payments.index'))->assertForbidden();
        $this->actingAs($this->speaker)->get(route('manage.events.index'))->assertForbidden();
        $this->actingAs($this->speaker)->post(route('manage.events.speakers.store', $this->upcoming), ['user_id' => $this->speaker->id])->assertForbidden();

        // Their own event page shows the speaker card, never the ticket box.
        $this->actingAs($this->speaker)->get(route('events.show', $this->upcoming))
            ->assertOk()
            ->assertSee('Speak at this event')
            ->assertDontSee('seats left')
            ->assertDontSee('Register for');
    }

    public function test_speakers_only_open_events_they_are_linked_to_or_that_take_proposals(): void
    {
        $unrelated = Event::factory()->create();
        $hidden = Event::factory()->draft()->create();
        $calling = Event::factory()->acceptingSpeakerProposals()->create(['title' => 'Call Open Expo']);
        $otherSpeakersEvent = Event::factory()->create(['title' => 'Someone Else Summit']);
        $otherSpeakersEvent->speakers()->attach(User::factory()->speaker()->create());

        $this->actingAs($this->speaker)->get(route('events.show', $unrelated))->assertNotFound();
        $this->actingAs($this->speaker)->get(route('events.show', $hidden))->assertNotFound();
        $this->actingAs($this->speaker)->get(route('events.show', $calling))->assertOk()->assertSee('Apply to speak');
        $this->actingAs($this->speaker)->get(route('speaker.sessions.show', $otherSpeakersEvent))->assertNotFound();
        $this->actingAs($this->speaker)->get(route('speaker.events'))
            ->assertOk()
            ->assertSee('Houston Supply Chain Expo')
            ->assertSee('Call Open Expo')
            ->assertDontSee('Someone Else Summit');
    }

    public function test_the_home_page_sends_a_speaker_to_their_portal(): void
    {
        $this->actingAs($this->speaker)->get(route('home'))->assertRedirectToRoute('speaker.dashboard');
        $this->actingAs(User::factory()->create())->get(route('home'))->assertOk();
    }

    public function test_a_workshop_speaker_can_open_the_expo_around_it_but_not_its_sibling_expos(): void
    {
        $expo = Event::factory()->create(['title' => 'Rotterdam Supply Chain Expo']);
        $workshop = Event::factory()->create(['parent_id' => $expo->id, 'chapter_id' => $expo->chapter_id, 'title' => 'Workshop: Cold Chain Monitoring Hands-On']);
        $sibling = Event::factory()->create(['parent_id' => Event::factory()->create()->id]);
        $workshop->speakers()->attach($this->speaker, ['topic' => 'Sensors and alerts']);

        $this->actingAs($this->speaker)->get(route('events.show', $expo))->assertOk()->assertSee('My assigned events');
        $this->actingAs($this->speaker)->get(route('events.show', $sibling))->assertNotFound();
        // The same workshop title in another city is told apart by the expo it belongs to.
        $this->actingAs($this->speaker)->get(route('speaker.events'))->assertSee('Part of Rotterdam Supply Chain Expo');
    }

    public function test_long_lists_are_paged_and_the_materials_page_lists_only_real_deadlines(): void
    {
        $events = Event::factory()->count(11)->sequence(fn ($sequence) => [
            'title' => 'Speaking Event '.($sequence->index + 1),
            'starts_at' => now()->addDays(20 + $sequence->index),
            'ends_at' => now()->addDays(20 + $sequence->index)->addHours(8),
        ])->create();
        $events->each(fn (Event $event, int $i) => $event->speakers()->attach($this->speaker, [
            'materials_due_at' => $i === 0 ? now()->addDays(15) : null,
        ]));

        // Twelve upcoming engagements: ten on the first page, the rest on the second.
        $this->actingAs($this->speaker)->get(route('speaker.events'))->assertSee('Speaking Event 9')->assertDontSee('Speaking Event 10');
        $this->actingAs($this->speaker)->get(route('speaker.events', ['page' => 2]))->assertSee('Speaking Event 10')->assertSee('Speaking Event 11');

        $deadlines = (string) str($this->actingAs($this->speaker)->get(route('speaker.materials'))->getContent())->between('Upcoming deadlines', '</div>');
        $this->assertStringContainsString('Speaking Event 1<', $deadlines);
        $this->assertStringNotContainsString('Speaking Event 2<', $deadlines);
        $this->assertStringNotContainsString('Houston Supply Chain Expo', $deadlines);
    }

    public function test_assigned_events_are_filtered_and_cancelled_ones_are_kept_with_a_notice(): void
    {
        $cancelled = Event::factory()->cancelled()->create(['title' => 'Called Off Forum', 'starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(6)]);
        $cancelled->speakers()->attach($this->speaker, ['topic' => 'Old topic']);
        Material::factory()->create(['event_id' => $cancelled->id, 'uploaded_by' => $this->speaker->id, 'status' => Material::PENDING, 'title' => 'Kept slides']);

        $this->actingAs($this->speaker)->get(route('speaker.events'))
            ->assertSee('Houston Supply Chain Expo')
            ->assertDontSee('Called Off Forum');

        $this->actingAs($this->speaker)->get(route('speaker.events', ['show' => 'cancelled']))
            ->assertSee('Called Off Forum')
            ->assertSee('The speaking engagement is no longer active');

        $this->actingAs($this->speaker)->get(route('speaker.sessions.show', $cancelled))
            ->assertOk()
            ->assertSee('This event was cancelled')
            ->assertSee('Kept slides')
            ->assertDontSee('Submit a file');
        $this->upload($cancelled)->assertSessionHas('error');
    }

    public function test_a_speaker_submits_materials_for_review_and_they_stay_private_until_approved(): void
    {
        Notification::fake();
        $manager = User::factory()->chapterManager($this->upcoming->chapter)->create();
        $attendee = Registration::factory()->for($this->upcoming)->create()->user;
        $otherSpeaker = User::factory()->speaker()->create();
        $this->upcoming->speakers()->attach($otherSpeaker);

        $this->upload($this->upcoming)->assertSessionHas('success');

        $material = Material::sole();
        $this->assertSame(Material::PENDING, $material->status);
        Storage::disk('local')->assertExists($material->path);
        Notification::assertSentTo($this->speaker, MaterialSubmitted::class, fn ($n) => ! $n->forOrganisers);
        Notification::assertSentTo($manager, MaterialSubmitted::class, fn ($n) => $n->forOrganisers);

        $this->actingAs($this->speaker)->get(route('materials.download', $material))->assertOk();
        $this->actingAs($attendee)->get(route('materials.download', $material))->assertForbidden();
        $this->actingAs($otherSpeaker)->get(route('materials.download', $material))->assertForbidden();
        $this->actingAs($this->speaker)->get(route('speaker.materials'))->assertSee('Presentation slides')->assertSee('Awaiting review');

        $this->actingAs($manager)->post(route('manage.materials.review', $material), ['decision' => 'approve'])->assertSessionHas('success');

        $this->assertTrue($material->refresh()->isApproved());
        Notification::assertSentTo($this->speaker, MaterialReviewed::class);
        $this->actingAs($attendee)->get(route('materials.download', $material))->assertOk();
        $this->actingAs($otherSpeaker)->get(route('materials.download', $material))->assertOk();
    }

    public function test_asking_for_changes_needs_a_note_and_a_new_version_goes_back_to_review(): void
    {
        $manager = User::factory()->chapterManager($this->upcoming->chapter)->create();
        $this->upload($this->upcoming);
        $material = Material::sole();
        $oldPath = $material->path;

        $this->actingAs($manager)->post(route('manage.materials.review', $material), ['decision' => 'reject'])->assertSessionHasErrorsIn('review', 'review_note');
        $this->actingAs($manager)->post(route('manage.materials.review', $material), ['decision' => 'reject', 'review_note' => 'Please add the agenda slide.']);
        $this->assertSame(Material::REJECTED, $material->refresh()->status);

        $this->actingAs(User::factory()->speaker()->create())->post(route('materials.replace', $material), ['file' => UploadedFile::fake()->create('mine.pdf', 10, 'application/pdf')])->assertNotFound();

        $this->actingAs($this->speaker)->post(route('materials.replace', $material), ['file' => UploadedFile::fake()->create('slides-v2.pdf', 300, 'application/pdf')])
            ->assertSessionHas('success');

        $material->refresh();
        $this->assertSame(Material::PENDING, $material->status);
        $this->assertSame('slides-v2.pdf', $material->original_name);
        $this->assertNull($material->review_note);
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($material->path);
    }

    public function test_after_the_deadline_only_the_organisers_can_change_files(): void
    {
        $manager = User::factory()->chapterManager($this->upcoming->chapter)->create();
        $this->upload($this->upcoming);
        $material = Material::sole();
        $this->upcoming->speakerInvitations()->updateExistingPivot($this->speaker->id, ['materials_due_at' => now()->subHour()]);

        $this->upload($this->upcoming, 'late.pdf')->assertSessionHas('error');
        $this->actingAs($this->speaker)->post(route('materials.replace', $material), ['file' => UploadedFile::fake()->create('late.pdf', 10, 'application/pdf')])->assertSessionHas('error');
        $this->actingAs($this->speaker)->delete(route('materials.destroy', $material))->assertSessionHas('error');
        $this->assertSame(1, Material::count());

        $this->actingAs($manager)->post(route('materials.store', $this->upcoming), [
            'title' => 'Final deck', 'file' => UploadedFile::fake()->create('final.pdf', 10, 'application/pdf'),
        ])->assertSessionHas('success');
        $this->assertSame(Material::APPROVED, Material::latest('id')->first()->status);
    }

    public function test_uploads_are_validated_and_only_reach_the_speakers_own_sessions(): void
    {
        $this->actingAs($this->speaker)->post(route('materials.store', $this->upcoming), [
            'title' => 'Script', 'file' => UploadedFile::fake()->create('run.php', 1, 'application/x-php'),
        ])->assertSessionHasErrorsIn('material', 'file');

        $notMine = Event::factory()->create();
        $this->actingAs($this->speaker)->post(route('materials.store', $notMine), [
            'title' => 'Slides', 'file' => UploadedFile::fake()->create('s.pdf', 10, 'application/pdf'),
        ])->assertForbidden();
        $this->actingAs($this->speaker)->post(route('speaker.materials.store'), [
            'event_id' => $notMine->id, 'title' => 'Slides', 'file' => UploadedFile::fake()->create('s.pdf', 10, 'application/pdf'),
        ])->assertNotFound();

        $this->actingAs($this->speaker)->post(route('speaker.materials.store'), [
            'event_id' => $this->upcoming->id, 'title' => 'Slides', 'file' => UploadedFile::fake()->create('s.pdf', 10, 'application/pdf'),
        ])->assertSessionHas('success');
        $this->assertSame($this->upcoming->id, Material::sole()->event_id);
    }

    public function test_certificates_are_only_for_sessions_that_took_place(): void
    {
        $past = Event::factory()->ended()->create(['title' => 'Last Year Summit']);
        $past->speakers()->attach($this->speaker);
        $cancelledPast = Event::factory()->ended()->create(['title' => 'Cancelled Past Forum', 'status' => 'cancelled']);
        $cancelledPast->speakers()->attach($this->speaker);
        $invitedPast = Event::factory()->ended()->create(['title' => 'Never Accepted Expo']);
        $invitedPast->speakerInvitations()->attach($this->speaker, ['status' => Event::SPEAKER_INVITED]);

        $this->actingAs($this->speaker)->get(route('speaker.certificates'))
            ->assertOk()
            ->assertSee('Last Year Summit')
            ->assertDontSee('Cancelled Past Forum')
            ->assertDontSee('Never Accepted Expo')
            ->assertDontSee('Houston Supply Chain Expo');

        $this->actingAs($this->speaker)->get(route('speaker.certificate', $past))->assertOk();
        $this->actingAs($this->speaker)->get(route('speaker.certificate', $cancelledPast))->assertForbidden();
        $this->actingAs($this->speaker)->get(route('speaker.certificate', $invitedPast))->assertNotFound();
        $this->actingAs($this->speaker)->get(route('speaker.certificate', $this->upcoming))->assertForbidden();
    }

    public function test_speakers_hear_about_schedule_and_session_changes(): void
    {
        Notification::fake();
        $manager = User::factory()->chapterManager($this->upcoming->chapter)->create();

        $this->actingAs($manager)->put(route('manage.events.speakers.update', [$this->upcoming, $this->speaker]), [
            'topic' => 'Supply chain innovation',
            'session_starts_at' => $this->upcoming->starts_at->copy()->addHour()->format('Y-m-d H:i'),
            'session_ends_at' => $this->upcoming->starts_at->copy()->addHours(2)->format('Y-m-d H:i'),
            'room' => 'Room 3C',
            'materials_due_at' => now()->addDays(5)->format('Y-m-d H:i'),
        ])->assertSessionHas('success');

        Notification::assertSentTo($this->speaker, SpeakerSessionChanged::class, fn ($n) => isset($n->changes['Room'], $n->changes['Session start']));
        $this->assertSame('Room 3C', $this->upcoming->speakers()->sole()->pivot->room);

        // A slot outside the event is refused.
        $this->actingAs($manager)->put(route('manage.events.speakers.update', [$this->upcoming, $this->speaker]), [
            'session_starts_at' => $this->upcoming->starts_at->copy()->subDays(3)->format('Y-m-d H:i'),
            'session_ends_at' => $this->upcoming->starts_at->copy()->subDays(3)->addHour()->format('Y-m-d H:i'),
        ])->assertSessionHasErrorsIn('session'.$this->speaker->id, 'session_starts_at');
    }

    public function test_a_reminder_goes_out_once_when_materials_are_due_soon_and_nothing_is_uploaded(): void
    {
        Notification::fake();
        $this->upcoming->speakerInvitations()->updateExistingPivot($this->speaker->id, ['materials_due_at' => now()->addDay()]);
        $done = User::factory()->speaker()->create();
        $this->upcoming->speakers()->attach($done, ['materials_due_at' => now()->addDay()]);
        Material::factory()->create(['event_id' => $this->upcoming->id, 'uploaded_by' => $done->id]);

        $this->artisan('speakers:remind-materials')->assertSuccessful();
        $this->artisan('speakers:remind-materials')->assertSuccessful();

        Notification::assertSentToTimes($this->speaker, SpeakerMaterialsDue::class, 1);
        Notification::assertNotSentTo($done, SpeakerMaterialsDue::class);
    }
}
