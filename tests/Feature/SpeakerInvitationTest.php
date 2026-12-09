<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\User;
use App\Notifications\EventCancelled;
use App\Notifications\SpeakerInvitationAnswered;
use App\Notifications\SpeakerInvited;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SpeakerInvitationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Event, 1: User, 2: User}
     */
    private function invitation(?Event $event = null): array
    {
        $event ??= Event::factory()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $speaker = User::factory()->speaker()->create();

        $this->actingAs($manager)->post(route('manage.events.speakers.store', $event), ['user_id' => $speaker->id, 'topic' => 'Cold chain basics'])
            ->assertSessionHas('success');

        return [$event, $manager, $speaker];
    }

    public function test_an_invited_speaker_is_not_on_the_programme_until_they_accept(): void
    {
        Notification::fake();
        [$event, $manager, $speaker] = $this->invitation();

        $this->assertSame(Event::SPEAKER_INVITED, $event->speakerInvitations()->sole()->pivot->status);
        $this->assertFalse($event->speakers()->exists());
        Notification::assertSentTo($speaker, SpeakerInvited::class);
        $this->actingAs(User::factory()->create())->get(route('events.show', $event))->assertSee('Speaker details will be announced soon.');
        $this->actingAs($speaker)->get(route('speaker.dashboard'))->assertSee('Invitation to speak at '.$event->title, false);
        $this->actingAs($speaker)->get(route('speaker.events'))->assertSee('Invitations awaiting your reply')->assertSee($event->title);

        $this->actingAs($speaker)->post(route('speaker.invitations.accept', $event))->assertSessionHas('success');

        $this->assertSame('Cold chain basics', $event->speakers()->sole()->pivot->topic);
        $this->assertTrue($speaker->sessions()->whereKey($event->id)->exists());
        Notification::assertSentTo($manager, SpeakerInvitationAnswered::class, fn ($n) => $n->accepted);
        $this->assertTrue(AuditLog::where('action', 'event.speaker_confirmed')->exists());
        $this->get(route('events.show', $event))->assertSee($speaker->name);
    }

    public function test_a_speaker_declines_with_a_note_and_can_be_invited_again(): void
    {
        Notification::fake();
        [$event, $manager, $speaker] = $this->invitation();

        $this->actingAs($speaker)->post(route('speaker.invitations.decline', $event), ['response_note' => 'Travelling that week.'])->assertSessionHas('success');

        $pivot = $event->speakerInvitations()->sole()->pivot;
        $this->assertSame(Event::SPEAKER_DECLINED, $pivot->status);
        $this->assertSame('Travelling that week.', $pivot->response_note);
        Notification::assertSentTo($manager, SpeakerInvitationAnswered::class, fn ($n) => ! $n->accepted && $n->note === 'Travelling that week.');
        $this->actingAs($manager)->get(route('manage.events.show', $event))->assertSee('Declined')->assertSee('Travelling that week.');

        // The answer is final: a later click cannot turn a decline into an acceptance.
        $this->actingAs($speaker)->post(route('speaker.invitations.accept', $event))->assertSessionHas('error');
        $this->assertFalse($event->speakers()->exists());

        $this->actingAs($manager)->post(route('manage.events.speakers.store', $event), ['user_id' => $speaker->id])->assertSessionHas('success');
        $this->assertSame(Event::SPEAKER_INVITED, $event->speakerInvitations()->sole()->pivot->status);
    }

    public function test_only_the_invited_speaker_can_answer_and_not_after_the_event_is_cancelled(): void
    {
        [$event, , $speaker] = $this->invitation();

        $this->actingAs(User::factory()->speaker()->create())->post(route('speaker.invitations.accept', $event))->assertNotFound();
        $this->actingAs(User::factory()->create())->post(route('speaker.invitations.accept', $event))->assertForbidden();

        $event->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'published_at' => now()->subDay()])->save();
        $this->actingAs($speaker)->post(route('speaker.invitations.accept', $event))->assertSessionHas('error');
        $this->assertSame(Event::SPEAKER_INVITED, $event->speakerInvitations()->sole()->pivot->status);
    }

    public function test_inviting_someone_already_invited_or_confirmed_only_updates_the_topic(): void
    {
        Notification::fake();
        [$event, $manager, $speaker] = $this->invitation();

        $this->actingAs($manager)->post(route('manage.events.speakers.store', $event), ['user_id' => $speaker->id, 'topic' => 'Cold chain, revised']);
        $this->actingAs($speaker)->post(route('speaker.invitations.accept', $event));
        $this->actingAs($manager)->post(route('manage.events.speakers.store', $event), ['user_id' => $speaker->id, 'topic' => 'Cold chain, final']);

        $pivot = $event->speakerInvitations()->sole()->pivot;
        $this->assertSame(Event::SPEAKER_CONFIRMED, $pivot->status);
        $this->assertSame('Cold chain, final', $pivot->topic);
        Notification::assertSentToTimes($speaker, SpeakerInvited::class, 1);
    }

    public function test_an_invited_speaker_can_open_a_draft_event_but_not_after_declining(): void
    {
        $draft = Event::factory()->draft()->create();
        [$event, , $speaker] = $this->invitation($draft);

        $this->actingAs($speaker)->get(route('events.show', $event))->assertOk()->assertSee('Accept invitation');

        $this->actingAs($speaker)->post(route('speaker.invitations.decline', $event));
        $this->actingAs($speaker)->get(route('events.show', $event))->assertNotFound();
    }

    public function test_withdrawing_an_invitation_and_cancelling_reach_invited_speakers(): void
    {
        Notification::fake();
        [$event, $manager, $speaker] = $this->invitation();

        $this->actingAs($manager)->post(route('manage.events.lifecycle', [$event, 'cancel']), ['cancellation_reason' => 'The venue flooded and is closed for repairs.']);
        Notification::assertSentTo($speaker, EventCancelled::class);

        $other = Event::factory()->create(['chapter_id' => $event->chapter_id]);
        $this->actingAs($manager)->post(route('manage.events.speakers.store', $other), ['user_id' => $speaker->id]);
        $this->actingAs($manager)->delete(route('manage.events.speakers.destroy', [$other, $speaker]))->assertSessionHas('success', 'Invitation withdrawn.');
        $this->assertFalse($other->speakerInvitations()->exists());
    }
}
