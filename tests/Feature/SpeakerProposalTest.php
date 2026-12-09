<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\SpeakerProposal;
use App\Models\User;
use App\Notifications\SpeakerProposalDecided;
use App\Notifications\SpeakerProposalReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SpeakerProposalTest extends TestCase
{
    use RefreshDatabase;

    /** @var array{topic: string, summary: string, experience: string, link: string} */
    private const PROPOSAL = [
        'topic' => 'Paperless customs in practice',
        'summary' => 'How three ports moved to digital declarations, what broke, and what we would do differently.',
        'experience' => 'Ten years running customs compliance for a freight forwarder.',
        'link' => 'https://example.com/talks',
    ];

    public function test_a_speaker_applies_to_an_event_with_an_open_call_and_its_managers_are_told(): void
    {
        Notification::fake();
        $event = Event::factory()->acceptingSpeakerProposals()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $otherManager = User::factory()->chapterManager(Chapter::factory()->create())->create();
        $speaker = User::factory()->speaker()->create();

        $this->actingAs($speaker)->get(route('events.show', $event))->assertOk()->assertSee('Apply to speak');
        $this->actingAs($speaker)->post(route('speaker.proposals.store', $event), self::PROPOSAL)
            ->assertRedirectToRoute('events.show', $event)
            ->assertSessionHas('success');

        $proposal = SpeakerProposal::sole();
        $this->assertSame(SpeakerProposal::PENDING, $proposal->status);
        $this->assertSame($speaker->id, $proposal->user_id);
        Notification::assertSentTo($manager, SpeakerProposalReceived::class);
        Notification::assertNotSentTo($otherManager, SpeakerProposalReceived::class);
        $this->assertTrue(AuditLog::where('action', 'proposal.submitted')->exists());
        $this->assertFalse($event->speakers()->whereKey($speaker->id)->exists());

        $this->actingAs($speaker)->get(route('events.show', $event))->assertSee('Under review')->assertDontSee('Apply to speak');
        $this->actingAs($speaker)->get(route('speaker.events'))->assertSee('My proposals')->assertSee(self::PROPOSAL['topic']);
    }

    public function test_proposals_are_refused_when_the_call_is_not_open(): void
    {
        $speaker = User::factory()->speaker()->create();
        $events = [
            'never opened' => Event::factory()->create(),
            'closing date passed' => Event::factory()->acceptingSpeakerProposals()->create(['speaker_proposals_close_at' => now()->subHour()]),
            'already started' => Event::factory()->acceptingSpeakerProposals()->happeningNow()->create(['speaker_proposals_close_at' => null]),
            'cancelled' => Event::factory()->acceptingSpeakerProposals()->cancelled()->create(),
        ];

        foreach ($events as $case => $event) {
            $this->actingAs($speaker)->post(route('speaker.proposals.store', $event), self::PROPOSAL)->assertSessionHas('error');
            $this->assertSame(0, SpeakerProposal::count(), $case);
        }

        // A draft is not public, so its call is not even there to answer.
        $draft = Event::factory()->acceptingSpeakerProposals()->draft()->create();
        $this->actingAs($speaker)->post(route('speaker.proposals.store', $draft), self::PROPOSAL)->assertNotFound();
    }

    public function test_only_guest_speakers_can_apply_and_the_proposal_is_validated(): void
    {
        $event = Event::factory()->acceptingSpeakerProposals()->create();

        $this->actingAs(User::factory()->create())->post(route('speaker.proposals.store', $event), self::PROPOSAL)->assertForbidden();
        $this->actingAs(User::factory()->speaker()->create())
            ->post(route('speaker.proposals.store', $event), ['topic' => '', 'summary' => 'Too short', 'link' => 'javascript:alert(1)'])
            ->assertSessionHasErrorsIn('proposal', ['topic', 'summary', 'link']);

        $this->assertSame(0, SpeakerProposal::count());
    }

    public function test_a_speaker_sends_one_proposal_per_event_and_can_resend_only_after_withdrawing(): void
    {
        $proposal = SpeakerProposal::factory()->create();
        $speaker = $proposal->speaker;

        $this->actingAs($speaker)->post(route('speaker.proposals.store', $proposal->event), self::PROPOSAL)->assertSessionHas('error');

        $this->actingAs($speaker)->post(route('speaker.proposals.withdraw', $proposal))->assertSessionHas('success');
        $this->assertSame(SpeakerProposal::WITHDRAWN, $proposal->refresh()->status);

        $this->actingAs($speaker)->post(route('speaker.proposals.store', $proposal->event), self::PROPOSAL)->assertSessionHas('success');
        $this->assertSame(SpeakerProposal::PENDING, $proposal->refresh()->status);
        $this->assertSame(self::PROPOSAL['topic'], $proposal->topic);
        $this->assertSame(1, SpeakerProposal::count());
    }

    public function test_only_the_author_can_withdraw_and_only_while_it_is_under_review(): void
    {
        $proposal = SpeakerProposal::factory()->create();

        $this->actingAs(User::factory()->speaker()->create())->post(route('speaker.proposals.withdraw', $proposal))->assertNotFound();

        $proposal->forceFill(['status' => SpeakerProposal::DECLINED])->save();
        $this->actingAs($proposal->speaker)->post(route('speaker.proposals.withdraw', $proposal))->assertSessionHas('error');
        $this->assertSame(SpeakerProposal::DECLINED, $proposal->refresh()->status);
    }

    public function test_accepting_a_proposal_puts_the_speaker_on_the_programme_once(): void
    {
        Notification::fake();
        $proposal = SpeakerProposal::factory()->create();
        $event = $proposal->event;
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs($manager)->post(route('manage.events.proposals.decide', [$event, $proposal]), ['decision' => 'accept'])
            ->assertSessionHas('success');

        $this->assertSame(SpeakerProposal::ACCEPTED, $proposal->refresh()->status);
        $this->assertSame($manager->id, $proposal->decided_by);
        $this->assertSame($proposal->topic, $event->speakers()->sole()->pivot->topic);
        Notification::assertSentTo($proposal->speaker, SpeakerProposalDecided::class);
        $this->get(route('events.show', $event))->assertSee($proposal->speaker->name);

        $this->actingAs($manager)->post(route('manage.events.proposals.decide', [$event, $proposal]), ['decision' => 'decline', 'decision_note' => 'Changed our mind'])
            ->assertSessionHas('error');
        $this->assertSame(SpeakerProposal::ACCEPTED, $proposal->refresh()->status);
    }

    public function test_declining_a_proposal_needs_a_reason_the_speaker_sees(): void
    {
        Notification::fake();
        $proposal = SpeakerProposal::factory()->create();
        $event = $proposal->event;
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs($manager)->post(route('manage.events.proposals.decide', [$event, $proposal]), ['decision' => 'decline'])
            ->assertSessionHasErrorsIn('decision', ['decision_note']);
        $this->assertTrue($proposal->refresh()->isPending());

        $this->actingAs($manager)->post(route('manage.events.proposals.decide', [$event, $proposal]), ['decision' => 'decline', 'decision_note' => 'The programme is full this year.'])
            ->assertSessionHas('success');

        $this->assertSame(SpeakerProposal::DECLINED, $proposal->refresh()->status);
        $this->assertFalse($event->speakerInvitations()->exists());
        Notification::assertSentTo($proposal->speaker, SpeakerProposalDecided::class);
        $this->actingAs($proposal->speaker)->get(route('events.show', $event))->assertSee('The programme is full this year.');
    }

    public function test_only_the_events_own_managers_decide_its_proposals(): void
    {
        $proposal = SpeakerProposal::factory()->create();
        $event = $proposal->event;
        $otherEvent = Event::factory()->create(['chapter_id' => $event->chapter_id]);
        $outsider = User::factory()->chapterManager(Chapter::factory()->create())->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs($outsider)->post(route('manage.events.proposals.decide', [$event, $proposal]), ['decision' => 'accept'])->assertForbidden();
        $this->actingAs($proposal->speaker)->post(route('manage.events.proposals.decide', [$event, $proposal]), ['decision' => 'accept'])->assertForbidden();
        // A proposal is only decided through its own event's address.
        $this->actingAs($manager)->post(route('manage.events.proposals.decide', [$otherEvent, $proposal]), ['decision' => 'accept'])->assertNotFound();

        $this->assertTrue($proposal->refresh()->isPending());
    }

    public function test_a_manager_opens_and_closes_the_call_for_speakers(): void
    {
        $event = Event::factory()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $outsider = User::factory()->chapterManager(Chapter::factory()->create())->create();

        $this->actingAs($outsider)->put(route('manage.events.speaker-call', $event), ['open' => 1])->assertForbidden();
        $this->actingAs($manager)->put(route('manage.events.speaker-call', $event), ['open' => 1, 'close_at' => $event->starts_at->copy()->addDay()->format('Y-m-d H:i')])
            ->assertSessionHasErrors('close_at');
        $this->assertFalse($event->refresh()->acceptsSpeakerProposals());

        $closeAt = $event->starts_at->copy()->subDays(2);
        $this->actingAs($manager)->put(route('manage.events.speaker-call', $event), ['open' => 1, 'close_at' => $closeAt->format('Y-m-d H:i')])
            ->assertSessionHas('success');
        $this->assertTrue($event->refresh()->acceptsSpeakerProposals());
        $this->assertTrue($event->speaker_proposals_close_at->equalTo($closeAt->startOfMinute()));
        $this->get(route('events.show', $event))->assertSee('Call for speakers');

        $this->actingAs($manager)->put(route('manage.events.speaker-call', $event), ['open' => 0])->assertSessionHas('success');
        $this->assertFalse($event->refresh()->acceptsSpeakerProposals());
        $this->assertSame(2, AuditLog::whereIn('action', ['event.speaker_call_opened', 'event.speaker_call_closed'])->count());
    }
}
