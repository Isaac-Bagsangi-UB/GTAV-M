<?php

namespace Tests\Feature;

use App\Events\EventSeatsChanged;
use App\Events\TicketScanned;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\ChapterStatusChanged;
use App\Notifications\GateAssignmentChanged;
use App\Notifications\SecurityAlert;
use App\Notifications\SignalNotification;
use App\Support\Realtime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class SignalNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_are_stored_with_the_signal_payload_and_listed_in_the_bell(): void
    {
        $user = User::factory()->create();
        $user->notify(new SecurityAlert('Your password was changed', 'If this was not you, reset it now.'));

        $stored = $user->notifications()->sole();
        $this->assertSame('signal', $stored->type);
        $this->assertSame('security', $stored->data['kind']);
        $this->assertTrue($stored->data['urgent']);

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Notifications, 1 unread', false)
            ->assertSee('Your password was changed');
    }

    public function test_the_feed_and_read_marks_only_reach_the_owners_notifications(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $owner->notify(new SecurityAlert('Owner only', 'Private to the owner.'));
        $id = $owner->notifications()->sole()->id;

        $this->actingAs($other)->getJson(route('notifications.feed'))->assertOk()->assertJson(['unread' => 0, 'items' => []]);
        $this->actingAs($other)->postJson(route('notifications.read', $id))->assertNotFound();
        $this->assertNull($owner->notifications()->sole()->read_at);

        $this->actingAs($owner)->getJson(route('notifications.feed'))
            ->assertOk()
            ->assertJsonPath('unread', 1)
            ->assertJsonPath('items.0.id', $id)
            ->assertJsonPath('items.0.title', 'Owner only');
        $this->actingAs($owner)->postJson(route('notifications.read', $id))->assertOk()->assertJson(['unread' => 0]);
    }

    public function test_the_feed_returns_only_what_arrived_after_the_given_time(): void
    {
        $user = User::factory()->create();
        $this->travelTo(now()->subMinutes(10));
        $user->notify(new SecurityAlert('Earlier', 'Seen before.'));
        $this->travelBack();
        $user->notify(new SecurityAlert('Later', 'New since.'));

        $this->actingAs($user)->getJson(route('notifications.feed', ['after' => now()->subMinutes(5)->toIso8601String()]))
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.title', 'Later');
    }

    public function test_deactivated_accounts_receive_nothing(): void
    {
        $inactive = User::factory()->deactivated()->create();

        $this->assertFalse((new SecurityAlert('x', 'y'))->shouldSend($inactive, 'database'));
        $this->assertInstanceOf(SignalNotification::class, new SecurityAlert('x', 'y'));
    }

    public function test_private_channels_admit_only_their_own_people(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '1',
        ]);
        // The test environment boots with the null broadcaster; register the real channel rules on Reverb's.
        require base_path('routes/channels.php');
        $event = Event::factory()->create();
        $staff = User::factory()->gateStaffAt($event)->create();
        $unassigned = User::factory()->gateStaff($event->chapter)->create();
        $attendee = User::factory()->create();
        $auth = fn (User $user, string $channel) => $this->actingAs($user)->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);

        $auth($attendee, 'private-App.Models.User.'.$attendee->id)->assertOk();
        $auth($attendee, 'private-App.Models.User.'.$staff->id)->assertForbidden();
        $auth($staff, 'private-events.'.$event->id.'.gate')->assertOk();
        $auth($unassigned, 'private-events.'.$event->id.'.gate')->assertForbidden();
        $auth($attendee, 'private-events.'.$event->id.'.gate')->assertForbidden();
    }

    public function test_seat_changes_broadcast_publicly_only_for_public_events(): void
    {
        EventBus::fake([EventSeatsChanged::class]);
        $event = Event::factory()->create(['ticket_price' => 0]);

        $this->actingAs(User::factory()->create())->post(route('registrations.store', $event));

        EventBus::assertDispatched(EventSeatsChanged::class, fn (EventSeatsChanged $e) => $e->event->is($event)
            && $e->broadcastWith()['seats_left'] === $event->capacity - 1
            && ! array_key_exists('reference', $e->broadcastWith()));
        $this->assertFalse((new EventSeatsChanged(Event::factory()->draft()->create()))->broadcastWhen());
    }

    public function test_a_gate_scan_is_broadcast_to_the_events_gate_channel(): void
    {
        EventBus::fake([TicketScanned::class]);
        $event = Event::factory()->happeningNow()->create();
        $registration = Registration::factory()->for($event)->create();
        $staff = User::factory()->gateStaffAt($event)->create();

        $this->actingAs($staff)->postJson(route('gate.scan'), ['code' => $registration->reference_code, 'event_id' => $event->id])->assertOk();

        EventBus::assertDispatched(TicketScanned::class, fn (TicketScanned $e) => $e->broadcastOn()[0]->name === 'private-events.'.$event->id.'.gate'
            && $e->broadcastWith()['result'] === 'admitted'
            && $e->broadcastWith()['headcount']['checked_in'] === 1);
    }

    public function test_assignment_and_chapter_changes_notify_the_people_concerned(): void
    {
        Notification::fake();
        $event = Event::factory()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $staff = User::factory()->gateStaff($event->chapter)->create();
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();

        $this->actingAs($manager)->post(route('manage.events.staff.store', $event), ['staff_id' => $staff->id])->assertSessionHas('success');
        Notification::assertSentTo($staff, GateAssignmentChanged::class, fn ($n) => $n->assigned);

        $chapter = Chapter::factory()->create();
        $chapterManager = User::factory()->chapterManager($chapter)->create();
        $this->actingAs($admin)->post(route('admin.chapters.transition', [$chapter, 'deactivate']), ['status_reason' => 'Board re-election under way'])
            ->assertSessionHasNoErrors();
        Notification::assertSentTo([$chapterManager, $otherAdmin], ChapterStatusChanged::class);
        Notification::assertNotSentTo($admin, ChapterStatusChanged::class);
    }

    public function test_an_unreachable_websocket_server_is_skipped_for_a_while_instead_of_slowing_every_request(): void
    {
        Exceptions::fake();
        Broadcast::shouldReceive('event')->once()->andThrow(new RuntimeException('Connection refused'));
        $event = Event::factory()->create();

        Realtime::broadcast(new EventSeatsChanged($event));
        Realtime::broadcast(new EventSeatsChanged($event));

        $this->assertFalse(Realtime::available());
        Exceptions::assertReported(RuntimeException::class);
        $this->travel(2)->minutes();
        $this->assertTrue(Realtime::available());
    }

    public function test_changing_a_password_raises_a_security_alert_for_its_owner(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('profile.password'), [
            'current_password' => 'password', 'password' => 'N3w-Secure-Passphrase!', 'password_confirmation' => 'N3w-Secure-Passphrase!',
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->title === 'Your password was changed');
    }
}
