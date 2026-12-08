<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\PaymentAwaitingVerification;
use App\Notifications\PaymentRejected;
use App\Notifications\PaymentSubmitted;
use App\Notifications\RefundProcessed;
use App\Notifications\RefundRequested;
use App\Notifications\RegistrationConfirmed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PaymentVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_paid_registration_needs_a_payment_method_and_reference(): void
    {
        $event = Event::factory()->create(['ticket_price' => 150]);
        $attendee = User::factory()->create();

        $this->actingAs($attendee)->post(route('registrations.store', $event), ['payment_reference' => '<script>'])
            ->assertSessionHasErrors(['payment_method', 'payment_reference']);

        $this->assertSame(0, Registration::count());
    }

    public function test_submitting_a_payment_tells_the_attendee_and_the_events_reviewers_only(): void
    {
        Notification::fake();
        $event = Event::factory()->create(['ticket_price' => 150]);
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $otherManager = User::factory()->chapterManager(Chapter::factory()->create())->create();
        $admin = User::factory()->admin()->create();
        $inactiveAdmin = User::factory()->admin()->deactivated()->create();
        $attendee = User::factory()->create();

        $this->actingAs($attendee)->post(route('registrations.store', $event), ['payment_method' => 'bank_transfer', 'payment_reference' => 'TRX-1001']);

        Notification::assertSentTo($attendee, PaymentSubmitted::class);
        Notification::assertSentTo([$manager, $admin], PaymentAwaitingVerification::class);
        Notification::assertNotSentTo([$otherManager, $inactiveAdmin], PaymentAwaitingVerification::class);
    }

    public function test_a_chapter_manager_verifies_a_payment_once_and_the_ticket_is_issued(): void
    {
        Notification::fake();
        $registration = Registration::factory()->pendingPayment()->create();
        $manager = User::factory()->chapterManager($registration->event->chapter)->create();

        $this->actingAs($manager)->post(route('manage.payments.verify', $registration))->assertSessionHas('success');

        $registration->refresh();
        $this->assertSame(Registration::CONFIRMED, $registration->status);
        $this->assertSame(Registration::PAYMENT_VERIFIED, $registration->payment_status);
        $this->assertSame($manager->id, $registration->verified_by);
        Notification::assertSentTo($registration->user, RegistrationConfirmed::class, fn ($n) => $n->paymentVerified);
        $this->actingAs($registration->user)->get(route('registrations.pass', $registration))->assertOk();

        // A second click (or a second reviewer) changes nothing and is told so.
        $this->actingAs($manager)->post(route('manage.payments.verify', $registration))->assertSessionHas('error');
        $this->assertSame(1, AuditLog::where('action', 'payment.verified')->count());
    }

    public function test_managers_of_other_chapters_and_attendees_cannot_decide_payments(): void
    {
        $registration = Registration::factory()->pendingPayment()->create();
        $outsider = User::factory()->chapterManager(Chapter::factory()->create())->create();

        $this->actingAs($outsider)->post(route('manage.payments.verify', $registration))->assertForbidden();
        $this->actingAs($outsider)->post(route('manage.payments.reject', $registration), ['reason' => 'Not found in statement'])->assertForbidden();
        $this->actingAs($registration->user)->post(route('manage.payments.verify', $registration))->assertForbidden();

        $this->assertSame(Registration::PENDING, $registration->fresh()->status);
    }

    public function test_the_payments_list_shows_a_manager_only_their_own_chapters_payments(): void
    {
        $mine = Registration::factory()->pendingPayment()->create();
        $theirs = Registration::factory()->pendingPayment()->create();
        $manager = User::factory()->chapterManager($mine->event->chapter)->create();

        $this->actingAs($manager)->get(route('manage.payments.index'))
            ->assertOk()
            ->assertSee($mine->payment_reference)
            ->assertDontSee($theirs->payment_reference)
            ->assertDontSee('Refund requests');
    }

    public function test_rejecting_a_payment_needs_a_reason_and_releases_the_seat(): void
    {
        Notification::fake();
        $event = Event::factory()->capacity(1)->create();
        $registration = Registration::factory()->for($event)->pendingPayment()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        $this->assertSame(0, $event->fresh()->seatsLeft());

        $this->actingAs($manager)->post(route('manage.payments.reject', $registration), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($manager)->post(route('manage.payments.reject', $registration), ['reason' => 'No matching transfer received'])->assertSessionHas('success');

        $registration->refresh();
        $this->assertSame(Registration::CANCELLED, $registration->status);
        $this->assertSame('failed', $registration->transactionState());
        $this->assertSame(1, $event->fresh()->seatsLeft());
        Notification::assertSentTo($registration->user, PaymentRejected::class);
    }

    public function test_refunds_are_requested_by_the_ticket_holder_and_processed_by_administrators_only(): void
    {
        Notification::fake();
        $event = Event::factory()->cancelled()->create();
        $registration = Registration::factory()->for($event)->create();
        $admin = User::factory()->admin()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs(User::factory()->create())->post(route('registrations.refund', $registration), ['reason' => 'The event was cancelled'])->assertForbidden();
        $this->actingAs($registration->user)->post(route('registrations.refund', $registration), ['reason' => 'The event was cancelled'])->assertSessionHas('success');
        $this->assertSame(Registration::REFUND_REQUESTED, $registration->fresh()->refund_status);
        $this->assertSame('150.00', $registration->fresh()->refund_amount);
        Notification::assertSentTo($admin, RefundRequested::class);

        $this->actingAs($manager)->post(route('manage.payments.refund', $registration), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($admin)->post(route('manage.payments.refund', $registration), ['decision' => 'approve'])->assertSessionHas('success');

        $registration->refresh();
        $this->assertSame(Registration::REFUND_REFUNDED, $registration->refund_status);
        $this->assertSame(Registration::PAYMENT_REFUNDED, $registration->payment_status);
        Notification::assertSentTo($registration->user, RefundProcessed::class);

        // Processing it again changes nothing.
        $this->actingAs($admin)->post(route('manage.payments.refund', $registration), ['decision' => 'decline', 'note' => 'Duplicate'])->assertSessionHas('error');
    }

    public function test_refunds_are_refused_for_active_tickets_attended_events_and_unverified_payments(): void
    {
        $active = Registration::factory()->create();
        $attended = Registration::factory()->for(Event::factory()->cancelled())->checkedIn()->create();
        $pending = Registration::factory()->pendingPayment()->create();

        foreach ([$active, $attended, $pending] as $registration) {
            $this->actingAs($registration->user)->post(route('registrations.refund', $registration), ['reason' => 'Please refund me'])->assertSessionHas('error');
            $this->assertNull($registration->fresh()->refund_status);
        }
    }

    public function test_a_cancelled_events_tickets_are_void_and_their_passes_are_withheld(): void
    {
        $registration = Registration::factory()->for(Event::factory()->cancelled())->create();

        $this->actingAs($registration->user)->get(route('registrations.pass', $registration))->assertForbidden();
        $this->actingAs($registration->user)->get(route('registrations.index', ['show' => 'cancelled']))
            ->assertOk()
            ->assertSee('Your ticket is no longer valid.')
            ->assertSee('Request a refund');
    }

    public function test_the_status_endpoint_answers_only_the_registrations_owner(): void
    {
        $registration = Registration::factory()->pendingPayment()->create();

        $this->actingAs($registration->user)->getJson(route('registrations.status', $registration))
            ->assertOk()
            ->assertJson(['state' => 'pending', 'payment' => 'Awaiting verification']);
        $this->actingAs(User::factory()->create())->getJson(route('registrations.status', $registration))->assertForbidden();
    }
}
