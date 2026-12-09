<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Services\ChapterReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ticket revenue counts verified payments for events that go ahead. Pending, failed and refunded payments are not
 * revenue, a free ticket is worth nothing, and a cancelled event recognises no revenue while its payments stay on record.
 */
class RevenueReportingTest extends TestCase
{
    use RefreshDatabase;

    private Chapter $chapter;

    private Event $completed;

    private Event $cancelled;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chapter = Chapter::factory()->create();

        $this->completed = Event::factory()->ended()->create(['chapter_id' => $this->chapter->id, 'ticket_price' => 150]);
        Registration::factory()->count(2)->create(['event_id' => $this->completed->id, 'amount_paid' => 150]);
        Registration::factory()->pendingPayment()->create(['event_id' => $this->completed->id, 'amount_paid' => 150]);
        Registration::factory()->cancelled()->create(['event_id' => $this->completed->id, 'amount_paid' => 150, 'payment_status' => Registration::PAYMENT_FAILED]);
        Registration::factory()->cancelled()->create(['event_id' => $this->completed->id, 'amount_paid' => 150, 'payment_status' => Registration::PAYMENT_REFUNDED, 'refund_status' => Registration::REFUND_REFUNDED, 'refunded_amount' => 150]);

        $free = Event::factory()->ended()->create(['chapter_id' => $this->chapter->id, 'ticket_price' => 0]);
        Registration::factory()->create(['event_id' => $free->id, 'amount_paid' => 0, 'payment_status' => Registration::PAYMENT_NOT_REQUIRED]);

        $this->cancelled = Event::factory()->cancelled()->create(['chapter_id' => $this->chapter->id, 'ticket_price' => 200]);
        Registration::factory()->count(3)->create(['event_id' => $this->cancelled->id, 'amount_paid' => 200]);
    }

    public function test_only_verified_payments_for_events_that_go_ahead_count_as_revenue(): void
    {
        $reports = app(ChapterReportService::class);

        $row = $reports->chapters($this->chapter->id)->sole();
        $this->assertSame(300.0, $row['revenue']);
        $this->assertSame(300.0, $reports->totals(collect([$row]))['revenue']);

        $byEvent = $reports->eventsQuery($this->chapter->id)->get()->mapWithKeys(fn (Event $e) => [$e->id => (float) $e->revenue]);
        $this->assertSame(300.0, $byEvent[$this->completed->id]);
        $this->assertSame(0.0, $byEvent[$this->cancelled->id]);

        // Generating the figures again gives the same answer: nothing is added twice.
        $this->assertEquals($row, $reports->chapters($this->chapter->id)->sole());
    }

    public function test_a_cancelled_event_keeps_its_payment_records_and_its_refunds_stay_visible(): void
    {
        $this->assertSame(3, $this->cancelled->registrations()->where('payment_status', Registration::PAYMENT_VERIFIED)->count());
        $this->assertEquals(600, $this->cancelled->registrations()->sum('amount_paid'));

        $this->cancelled->registrations()->first()->forceFill([
            'refund_status' => Registration::REFUND_REQUESTED, 'refund_requested_at' => now(),
        ])->save();

        $this->actingAs(User::factory()->admin()->create())->get(route('manage.payments.index', ['tab' => 'refunds']))
            ->assertOk()->assertSee($this->cancelled->title);
    }

    public function test_the_dashboard_and_api_show_the_same_revenue(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('manage.dashboard', ['chapter' => $this->chapter->id]))
            ->assertOk()->assertViewHas('totals', fn (array $totals) => $totals['revenue'] === 300.0);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/reports/chapters/'.$this->chapter->id)->assertOk()
            ->assertJsonPath('data.revenue', 300)
            ->assertJsonFragment(['id' => $this->cancelled->id, 'revenue' => 0]);
    }
}
