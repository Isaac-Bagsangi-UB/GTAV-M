<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Registration;
use App\Models\RegistrationCorrection;
use App\Models\User;
use App\Services\ChapterReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Tests\TestCase;

/**
 * Partial refunds and corrections to received payments: the money kept is recalculated, and every earlier value
 * survives in the correction history and the audit log.
 */
class PaymentCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->admin()->create();
    }

    private function refundRequest(Event $event, float $paid = 200): Registration
    {
        return Registration::factory()->for($event)->cancelled()->create([
            'amount_paid' => $paid, 'refund_status' => Registration::REFUND_REQUESTED,
            'refund_amount' => $paid, 'refund_requested_at' => now(), 'refund_reason' => 'I can no longer travel.',
        ]);
    }

    public function test_a_partial_refund_keeps_the_rest_of_the_payment_as_revenue(): void
    {
        $event = Event::factory()->ended()->create(['ticket_price' => 200]);
        $registration = $this->refundRequest($event);

        $this->actingAs($this->admin)->post(route('manage.payments.refund', $registration), [
            'decision' => 'approve', 'amount' => '150', 'note' => 'A $50 cancellation fee applies.',
        ])->assertSessionHas('success');

        $registration->refresh();
        $this->assertSame(Registration::PAYMENT_PARTIALLY_REFUNDED, $registration->payment_status);
        $this->assertSame('150.00', $registration->refunded_amount);
        $this->assertSame('200.00', $registration->refund_amount);
        $this->assertSame(50.0, $registration->netCollected());

        $row = app(ChapterReportService::class)->chapters($event->chapter_id)->sole();
        $this->assertSame([200.0, 150.0, 50.0, 50.0], [$row['collected'], $row['refunded'], $row['net_collected'], $row['revenue']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'refund.processed', 'description' => 'Refunded $150.00 of $200.00 for '.$registration->reference_code.': A $50 cancellation fee applies.']);
    }

    public function test_a_full_refund_leaves_nothing_and_a_refund_cannot_exceed_the_payment(): void
    {
        $event = Event::factory()->ended()->create();
        $full = $this->refundRequest($event);
        $tooMuch = $this->refundRequest($event);

        $this->actingAs($this->admin)->post(route('manage.payments.refund', $full), ['decision' => 'approve'])->assertSessionHas('success');
        $this->assertSame(Registration::PAYMENT_REFUNDED, $full->fresh()->payment_status);
        $this->assertSame(0.0, $full->fresh()->netCollected());

        $this->actingAs($this->admin)->post(route('manage.payments.refund', $tooMuch), ['decision' => 'approve', 'amount' => '250'])->assertSessionHasErrors('amount');
        $this->actingAs($this->admin)->post(route('manage.payments.refund', $tooMuch), ['decision' => 'approve', 'amount' => '0'])->assertSessionHasErrors('amount');
        $this->assertSame(Registration::REFUND_REQUESTED, $tooMuch->fresh()->refund_status);
    }

    public function test_an_administrator_corrects_a_payment_and_the_original_values_are_kept(): void
    {
        $registration = Registration::factory()->create(['amount_paid' => 150, 'payment_reference' => 'TRX-1001']);

        $this->actingAs($this->admin)->post(route('manage.payments.correct', $registration), [
            'amount_paid' => '120', 'payment_method' => 'bank_transfer', 'payment_reference' => 'TRX-1001',
            'reason' => 'The bank statement shows $120 received.',
        ])->assertSessionHas('success');

        $this->assertSame('120.00', $registration->fresh()->amount_paid);
        $correction = $registration->corrections()->sole();
        $this->assertSame(RegistrationCorrection::PAYMENT, $correction->kind);
        $this->assertSame(['amount_paid' => '150.00'], $correction->old);
        $this->assertSame(['amount_paid' => '120.00'], $correction->new);
        $this->assertSame($this->admin->id, $correction->corrected_by);
        $this->assertSame(['Amount: $150.00 → $120.00'], $correction->changes());

        $log = AuditLog::where('action', 'payment.corrected')->sole();
        $this->assertSame(['amount_paid' => '150.00'], $log->old_values);

        // The history is permanent.
        $this->expectException(LogicException::class);
        $correction->delete();
    }

    public function test_corrections_need_a_reason_a_change_and_a_received_payment(): void
    {
        $received = Registration::factory()->create(['amount_paid' => 150]);
        $pending = Registration::factory()->pendingPayment()->create();
        $refunded = Registration::factory()->cancelled()->create(['amount_paid' => 150, 'refunded_amount' => 100, 'payment_status' => Registration::PAYMENT_PARTIALLY_REFUNDED]);

        $this->actingAs($this->admin)->post(route('manage.payments.correct', $received), ['amount_paid' => '100'])
            ->assertSessionHasErrorsIn('correction'.$received->id, 'reason');
        $this->actingAs($this->admin)->post(route('manage.payments.correct', $received), ['amount_paid' => '150', 'reason' => 'Checking the amount'])
            ->assertSessionHas('error', 'These are the values already recorded. Nothing was changed.');
        $this->actingAs($this->admin)->post(route('manage.payments.correct', $pending), ['amount_paid' => '10', 'reason' => 'Wrong amount entered'])
            ->assertSessionHas('error');
        $this->actingAs($this->admin)->post(route('manage.payments.correct', $refunded), ['amount_paid' => '90', 'reason' => 'Wrong amount entered'])
            ->assertSessionHas('error', 'The amount cannot be less than the $100.00 already refunded.');

        $this->assertSame(0, RegistrationCorrection::count());
    }

    public function test_only_administrators_correct_payments_or_see_received_payments(): void
    {
        $registration = Registration::factory()->create();
        $manager = User::factory()->chapterManager($registration->event->chapter)->create();

        $this->actingAs($manager)->post(route('manage.payments.correct', $registration), ['amount_paid' => '1', 'reason' => 'Lowering the price'])->assertForbidden();
        $this->actingAs($manager)->get(route('manage.payments.index', ['tab' => 'received']))->assertOk()->assertDontSee('Received payments');
        $this->actingAs(User::factory()->gateStaff($registration->event->chapter)->create())
            ->post(route('manage.payments.correct', $registration), ['amount_paid' => '1', 'reason' => 'Lowering the price'])->assertForbidden();
        $this->assertSame('150.00', $registration->fresh()->amount_paid);

        $registration->corrections()->create(['kind' => RegistrationCorrection::PAYMENT, 'old' => ['payment_reference' => 'TRX-1'], 'new' => ['payment_reference' => 'TRX-2'], 'reason' => 'Typo in the reference', 'corrected_by' => $this->admin->id]);
        $this->actingAs($this->admin)->get(route('manage.payments.index', ['tab' => 'received', 'q' => $registration->reference_code]))
            ->assertOk()->assertSee('Corrected 1 time')->assertSee('Reference: TRX-1 → TRX-2')->assertSee('Typo in the reference');
    }

    public function test_registering_again_keeps_the_earlier_payment_in_the_history(): void
    {
        $event = Event::factory()->create(['ticket_price' => 0]);
        $earlier = Registration::factory()->for($event)->cancelled()->create(['amount_paid' => 80, 'payment_reference' => 'TRX-OLD']);

        $this->actingAs($earlier->user)->post(route('registrations.store', $event))->assertSessionHasNoErrors();

        $snapshot = $earlier->corrections()->sole();
        $this->assertSame('80.00', $snapshot->old['amount_paid']);
        $this->assertSame('TRX-OLD', $snapshot->old['payment_reference']);
        $this->assertSame(Registration::CONFIRMED, $earlier->fresh()->status);
    }
}
