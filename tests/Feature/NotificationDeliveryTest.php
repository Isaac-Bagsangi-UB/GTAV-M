<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\AccountAccessChanged;
use App\Notifications\AccountStatusChanged;
use App\Notifications\EventCancelled;
use App\Notifications\EventPublished;
use App\Notifications\RegistrationCancelled;
use App\Notifications\RegistrationMilestone;
use App\Notifications\SecurityAlert;
use App\Notifications\SpeakerInvited;
use App\Notifications\SpeakerRemoved;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

/**
 * Who hears about what, and that delivery holds up: stored once, pushed to the owner's private channel, never for a
 * rolled-back action, recoverable after being offline, and respecting each person's settings.
 */
class NotificationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function titles(User $user): array
    {
        return $user->notifications()->pluck('data')->pluck('title')->all();
    }

    public function test_publishing_tells_the_events_own_chapter_speakers_and_gate_staff_but_not_other_chapters(): void
    {
        $event = Event::factory()->draft()->registrationNotOpen()->create();
        $publisher = User::factory()->chapterManager($event->chapter)->create();
        $colleague = User::factory()->chapterManager($event->chapter)->create();
        $otherChapter = User::factory()->chapterManager(Chapter::factory()->create())->create();
        $speaker = User::factory()->speaker()->create();
        $event->speakerInvitations()->attach($speaker->id, ['status' => Event::SPEAKER_CONFIRMED]);
        $gate = User::factory()->gateStaffAt($event)->create();
        $attendee = User::factory()->create();

        $this->actingAs($publisher)->post(route('manage.events.lifecycle', [$event, 'publish']))->assertSessionHas('success');

        $this->assertSame(['Published: '.$event->title], $this->titles($colleague));
        $this->assertSame('admin', $colleague->notifications()->sole()->data['category']);
        $this->assertSame([], $this->titles($publisher), 'the person who published it is not told');
        $this->assertSame([], $this->titles($otherChapter));
        $this->assertSame([], $this->titles($attendee));
        $this->assertStringContainsString('speaking at is now open', $speaker->notifications()->sole()->data['body']);
        $this->assertStringContainsString('scan tickets for', $gate->notifications()->sole()->data['body']);
    }

    public function test_a_cancellation_reaches_ticket_holders_speakers_and_gate_staff_once(): void
    {
        $event = Event::factory()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $holder = Registration::factory()->for($event)->create()->user;
        $speaker = User::factory()->speaker()->create();
        $event->speakerInvitations()->attach($speaker->id, ['status' => Event::SPEAKER_CONFIRMED]);
        $gate = User::factory()->gateStaffAt($event)->create();
        $bystander = Registration::factory()->create()->user;

        $this->actingAs($manager)->post(route('manage.events.lifecycle', [$event, 'cancel']), ['cancellation_reason' => 'The venue flooded overnight.'])
            ->assertSessionHas('success');

        foreach ([$holder, $speaker, $gate] as $person) {
            $this->assertSame(1, $person->notifications()->count());
            $this->assertSame('critical', $person->notifications()->sole()->data['kind']);
        }
        $this->assertSame(0, $bystander->notifications()->count());

        // The same business event sent again (a retry) is not stored or shown twice.
        $holder->notify(new EventCancelled($event->fresh()));
        $this->assertSame(1, $holder->notifications()->count());
    }

    public function test_attendees_hear_about_their_own_registration_and_cancellation_and_gate_staff_are_not_flooded(): void
    {
        $event = Event::factory()->create(['ticket_price' => 0]);
        $attendee = User::factory()->create();
        $gate = User::factory()->gateStaffAt($event)->create();

        $this->actingAs($attendee)->post(route('registrations.store', $event))->assertSessionHasNoErrors();
        $registration = $attendee->registrations()->sole();
        $this->actingAs($attendee)->delete(route('registrations.destroy', $registration))->assertSessionHas('success');

        $this->assertEqualsCanonicalizing(['You are registered', 'Registration cancelled'], $this->titles($attendee));
        $this->assertSame(0, $gate->notifications()->count());
    }

    public function test_organisers_hear_each_registration_milestone_once(): void
    {
        $event = Event::factory()->capacity(4)->create(['ticket_price' => 0]);
        $manager = User::factory()->chapterManager($event->chapter)->create();
        [$first, $second, $third] = User::factory()->count(3)->create();

        $this->actingAs($first)->post(route('registrations.store', $event));
        $this->assertSame(0, $manager->notifications()->count());
        $this->actingAs($second)->post(route('registrations.store', $event));
        $this->assertSame(['50% registered: '.$event->title], $this->titles($manager));

        // Dropping below the line and crossing it again does not repeat it.
        $this->actingAs($second)->delete(route('registrations.destroy', $second->registrations()->sole()));
        $this->actingAs($third)->post(route('registrations.store', $event));
        $this->assertSame(1, $manager->notifications()->where('data->title', '50% registered: '.$event->title)->count());
    }

    public function test_speakers_hear_about_invitations_and_removal(): void
    {
        $event = Event::factory()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $speaker = User::factory()->speaker()->create();

        $this->actingAs($manager)->post(route('manage.events.speakers.store', $event), ['user_id' => $speaker->id, 'topic' => 'Trade finance'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->delete(route('manage.events.speakers.destroy', [$event, $speaker]))->assertSessionHas('success');

        $kinds = $speaker->notifications()->get()->map(fn ($n) => $n->data['title'])->all();
        $this->assertCount(2, $kinds);
        $this->assertContains('Invitation withdrawn: '.$event->title, $kinds);
    }

    public function test_role_changes_and_account_blocks_reach_the_person_concerned(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $chapter = Chapter::factory()->create();
        $user = User::factory()->create();

        $this->actingAs($admin)->put(route('admin.users.update', $user), ['role' => User::ROLE_MANAGER, 'chapter_id' => $chapter->id, 'reason' => 'Leads the chapter from June.'])
            ->assertSessionHasNoErrors();
        Notification::assertSentTo($user, AccountAccessChanged::class, fn ($n) => $n->chapterName === $chapter->name);

        $this->actingAs($admin)->patch(route('admin.users.suspend', $user), ['reason' => 'Under review'])->assertSessionHasNoErrors();
        // Signed out and blocked, so the notice goes by email only.
        Notification::assertSentTo($user, AccountStatusChanged::class, fn ($n, array $channels) => $channels === ['mail'] && $n->status === AccountStatusChanged::SUSPENDED);

        $this->actingAs($admin)->patch(route('admin.users.reactivate', $user))->assertSessionHasNoErrors();
        Notification::assertSentTo($user, AccountStatusChanged::class, fn ($n, array $channels) => $n->status === AccountStatusChanged::REACTIVATED && in_array('mail', $channels, true) && count($channels) === 3);
    }

    public function test_a_rolled_back_action_notifies_nobody(): void
    {
        $registration = Registration::factory()->cancelled()->create();

        try {
            DB::transaction(function () use ($registration) {
                $registration->user->notify(new RegistrationCancelled($registration));
                throw new RuntimeException('The save failed.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $registration->user->notifications()->count());

        $this->actingAs($registration->user)->delete(route('registrations.destroy', $registration))->assertSessionHas('error');
        $this->assertSame(0, $registration->user->notifications()->count(), 'a refused action sends nothing');
    }

    public function test_notifications_are_pushed_on_the_owners_private_channel_and_survive_a_broadcast_failure(): void
    {
        EventBus::fake([BroadcastNotificationCreated::class]);
        $user = User::factory()->create();
        $user->notify(new SecurityAlert('Live', 'Pushed to the owner.'));

        EventBus::assertDispatched(BroadcastNotificationCreated::class, fn ($e) => collect($e->broadcastOn())->map->name->all() === ['private-App.Models.User.'.$user->id]
            && $e->broadcastWith()['title'] === 'Live' && $e->broadcastWith()['id'] === $user->notifications()->sole()->id);
    }

    public function test_an_unavailable_websocket_server_keeps_the_saved_notification(): void
    {
        Exceptions::fake();
        Broadcast::extend('failing', fn () => new class extends NullBroadcaster
        {
            public function broadcast(array $channels, $event, array $payload = []): void
            {
                throw new RuntimeException('Connection refused');
            }
        });
        config(['broadcasting.connections.failing' => ['driver' => 'failing'], 'broadcasting.default' => 'failing']);
        $user = User::factory()->create();

        $user->notify(new SecurityAlert('Still saved', 'The socket was down.'));

        $this->assertSame(['Still saved'], $this->titles($user));
        Exceptions::assertReported(RuntimeException::class);
        $this->actingAs($user)->getJson(route('notifications.feed'))->assertJsonPath('items.0.title', 'Still saved')->assertJsonPath('unread', 1);
    }

    public function test_a_reconnecting_page_catches_up_without_losing_same_second_notifications(): void
    {
        $user = User::factory()->create();
        $this->freezeSecond();
        $cursor = now()->toIso8601String();
        $user->notify(new SecurityAlert('Same second', 'Stored right after the page last looked.'));

        $this->actingAs($user)->getJson(route('notifications.feed', ['after' => $cursor]))
            ->assertOk()->assertJsonPath('items.0.title', 'Same second')->assertJsonPath('items.0.category', 'account');
    }

    public function test_unread_counts_and_read_marks_stay_correct_across_signing_out_and_in(): void
    {
        $user = User::factory()->create();
        $user->notify(new SecurityAlert('First', 'One'));
        $user->notify(new SecurityAlert('Second', 'Two'));
        $first = $user->notifications()->where('data->title', 'First')->sole();

        $this->actingAs($user)->postJson(route('notifications.read', $first->id))->assertJson(['unread' => 1]);
        $this->post(route('logout'));
        $this->actingAs($user->fresh())->getJson(route('notifications.feed'))->assertJsonPath('unread', 1)->assertJsonCount(2, 'items');
        $this->actingAs($user)->postJson(route('notifications.read-all'))->assertJson(['unread' => 0]);
        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_refunds_reach_the_chapters_managers_and_corrections_reach_the_attendee(): void
    {
        $event = Event::factory()->ended()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $admin = User::factory()->admin()->create();
        $refund = Registration::factory()->for($event)->cancelled()->create([
            'refund_status' => Registration::REFUND_REQUESTED, 'refund_amount' => 150, 'refund_requested_at' => now(), 'refund_reason' => 'Travel cancelled.',
        ]);
        $paid = Registration::factory()->for($event)->create(['payment_reference' => 'TRX-1']);

        $this->actingAs($admin)->post(route('manage.payments.refund', $refund), ['decision' => 'approve', 'amount' => '100'])->assertSessionHas('success');
        $this->actingAs($admin)->post(route('manage.payments.correct', $paid), ['amount_paid' => '150', 'payment_reference' => 'TRX-2', 'reason' => 'Typo in the reference'])
            ->assertSessionHas('success');

        $this->assertSame(['Refund processed: '.$refund->reference_code], $this->titles($manager));
        $this->assertSame(['Refund completed'], $this->titles($refund->user));
        $correction = $paid->user->notifications()->sole();
        $this->assertSame('Your payment record was corrected', $correction->data['title']);
        $this->assertSame('Reference: TRX-1 → TRX-2.', $correction->data['body']);
        $this->assertStringNotContainsString('Typo', $correction->data['body'], 'the internal reason stays with staff');
    }

    public function test_optional_categories_can_be_muted_but_essential_ones_cannot(): void
    {
        $event = Event::factory()->capacity(2)->create(['ticket_price' => 0]);
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs($manager)->put(route('notifications.preferences'), ['muted' => ['milestones'], 'sound' => '1', 'desktop' => '0', 'email' => '0'])
            ->assertRedirect(route('profile.edit').'#notification-settings');
        $this->assertSame(['sound' => true, 'desktop' => false, 'email' => false, 'muted' => ['milestones']], $manager->fresh()->notification_preferences);
        $this->actingAs($manager)->put(route('notifications.preferences'), ['muted' => ['account']])->assertSessionHasErrors('muted.0');

        $manager->refresh()->notify(new RegistrationMilestone($event, 50, 1));
        $manager->notify(new SecurityAlert('Still delivered', 'Security cannot be muted.'));
        $this->assertSame(['Still delivered'], $this->titles($manager));
    }

    public function test_every_role_has_the_live_notification_bell(): void
    {
        $event = Event::factory()->create();
        foreach ([
            User::factory()->admin()->create(),
            User::factory()->chapterManager($event->chapter)->create(),
            User::factory()->create(),
            User::factory()->speaker()->create(),
            User::factory()->gateStaffAt($event)->create(),
        ] as $user) {
            $this->actingAs($user)->get(route($user->homeRoute()))
                ->assertOk()
                ->assertSee('data-signal-bell', false)
                ->assertSee('id="signal-config"', false)
                ->assertSee('js/signal.js', false);
        }
    }

    public function test_the_notification_page_filters_by_category(): void
    {
        $user = User::factory()->speaker()->create();
        $user->notify(new SecurityAlert('Security item', 'Account.'));
        $user->notify(new SpeakerRemoved(Event::factory()->create(), wasInvitation: true));

        $listed = fn (string $category) => $this->actingAs($user)->get(route('notifications.index', ['category' => $category]))
            ->assertOk()->viewData('notifications')->pluck('title')->all();

        $this->assertSame(['Invitation withdrawn: '.Event::sole()->title], $listed('assignments'));
        $this->assertCount(2, $listed('nonsense'), 'an unknown category shows everything');
    }

    public function test_notifications_declare_their_category_and_one_time_events_their_key(): void
    {
        $notification = new EventPublished(Event::factory()->create());
        $this->assertSame('admin', $notification->category());
        $this->assertSame('assignments', (new EventPublished(Event::factory()->create(), EventPublished::SPEAKER))->category());
        $this->assertNotNull($notification->dedupeKey());
        $this->assertNull((new SpeakerInvited(Event::factory()->create(), null))->dedupeKey());
    }
}
