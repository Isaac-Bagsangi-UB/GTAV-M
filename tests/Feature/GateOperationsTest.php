<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GateOperationsTest extends TestCase
{
    use RefreshDatabase;

    private function scan(User $staff, Event $event, string $code, ?string $device = null)
    {
        return $this->actingAs($staff)->postJson(route('gate.scan'), array_filter(['event_id' => $event->id, 'code' => $code, 'device' => $device]));
    }

    public function test_gate_staff_sign_in_to_gate_operations_and_signing_out_closes_it(): void
    {
        $event = Event::factory()->happeningNow()->create();
        $staff = User::factory()->gateStaffAt($event)->create();

        $this->post('/login', ['email' => $staff->email, 'password' => 'password'])->assertRedirectToRoute('gate.scanner');
        $this->get(route('gate.scanner'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertSee('Gate Operations');

        $this->post(route('logout'))->assertRedirectToRoute('home');
        $this->get(route('gate.scanner'))->assertRedirectToRoute('login');
        $this->assertSame(['auth.login', 'auth.logout'], AuditLog::whereIn('action', ['auth.login', 'auth.logout'])->orderBy('id')->pluck('action')->all());
    }

    public function test_gate_staff_see_only_announced_events_assigned_to_them(): void
    {
        $assigned = Event::factory()->happeningNow()->create(['title' => 'Assigned Expo']);
        $staff = User::factory()->gateStaffAt($assigned)->create();
        $draft = Event::factory()->draft()->for($assigned->chapter)->create(['title' => 'Assigned Draft']);
        $draft->staff()->attach($staff->id, ['assigned_by' => $staff->id]);
        Event::factory()->happeningNow()->for($assigned->chapter)->create(['title' => 'Unassigned Expo']);

        $this->actingAs($staff)->get(route('gate.events'))
            ->assertOk()
            ->assertSee('Assigned Expo')
            ->assertSee('Scan this event')
            ->assertDontSee('Assigned Draft')
            ->assertDontSee('Unassigned Expo');
    }

    public function test_an_unassigned_event_cannot_be_reached_by_changing_its_id(): void
    {
        $assigned = Event::factory()->happeningNow()->create();
        $other = Event::factory()->happeningNow()->for($assigned->chapter)->create();
        $ticket = Registration::factory()->for($other)->create();
        $staff = User::factory()->gateStaffAt($assigned)->create();

        $this->actingAs($staff)->get(route('gate.scanner', ['event' => $other->id]))->assertNotFound();
        $this->scan($staff, $other, $ticket->reference_code)->assertForbidden();
        $this->actingAs($staff)->getJson(route('gate.search', ['event_id' => $other->id, 'q' => 'any']))->assertForbidden();
        $this->actingAs($staff)->getJson(route('gate.attendance', ['event_id' => $other->id]))->assertForbidden();
        $this->actingAs($staff)->getJson(route('gate.attendance', ['event_id' => 999999]))->assertForbidden();

        $this->assertNull($ticket->fresh()->checked_in_at);
        $this->assertSame(0, CheckIn::count());
    }

    public function test_an_event_whose_doors_are_not_open_yet_is_listed_but_not_scannable(): void
    {
        $later = Event::factory()->create(['title' => 'Next Week Summit']);
        $ticket = Registration::factory()->for($later)->create();
        $staff = User::factory()->gateStaffAt($later)->create();

        $this->actingAs($staff)->get(route('gate.scanner', ['event' => $later->id]))
            ->assertOk()
            ->assertSee('SCANNING CLOSED')
            ->assertDontSee('Open camera');
        $this->scan($staff, $later, $ticket->reference_code)->assertJson(['result' => 'not_yet_valid', 'authorized' => false]);
        $this->assertNull($ticket->fresh()->checked_in_at);
    }

    public function test_each_validation_rule_gives_its_own_result_and_only_a_valid_ticket_is_admitted(): void
    {
        $event = Event::factory()->happeningNow()->create();
        $staff = User::factory()->gateStaffAt($event)->create();
        $valid = Registration::factory()->for($event)->create();
        $voided = Registration::factory()->for($event)->cancelled()->create();
        $unpaid = Registration::factory()->for($event)->pendingPayment()->create();
        $elsewhere = Registration::factory()->for(Event::factory()->happeningNow()->for($event->chapter))->create();

        $this->scan($staff, $event, $valid->qr_token)->assertJson(['result' => 'admitted', 'authorized' => true]);
        $this->scan($staff, $event, $valid->qr_token)->assertJson(['result' => 'duplicate', 'authorized' => false]);
        $this->scan($staff, $event, 'EX-NOPE0000')->assertJson(['result' => 'invalid']);
        $this->scan($staff, $event, $voided->reference_code)->assertJson(['result' => 'voided']);
        $this->scan($staff, $event, $unpaid->reference_code)->assertJson(['result' => 'voided']);
        $this->scan($staff, $event, $elsewhere->reference_code)
            ->assertJson(['result' => 'wrong_event', 'attendee' => null]);

        $this->assertNotNull($valid->fresh()->checked_in_at);
        $this->assertNull($voided->fresh()->checked_in_at);
        $this->assertNull($unpaid->fresh()->checked_in_at);
    }

    public function test_tickets_for_a_cancelled_or_finished_event_are_refused(): void
    {
        $cancelled = Event::factory()->happeningNow()->cancelled()->create();
        $ended = Event::factory()->create(['starts_at' => now()->subHours(5), 'ends_at' => now()->subHour()]);
        $staff = User::factory()->gateStaffAt($cancelled)->create();
        $ended->staff()->attach($staff->id, ['assigned_by' => $staff->id]);

        $this->scan($staff, $cancelled, Registration::factory()->for($cancelled)->create()->reference_code)->assertJson(['result' => 'cancelled']);
        $this->scan($staff, $ended, Registration::factory()->for($ended)->create()->reference_code)->assertJson(['result' => 'expired']);
    }

    public function test_live_figures_count_unique_entries_separately_from_refused_scans(): void
    {
        $event = Event::factory()->happeningNow()->capacity(50)->create();
        $staff = User::factory()->gateStaffAt($event)->create();
        $ticket = Registration::factory()->for($event)->create();

        $this->scan($staff, $event, $ticket->reference_code);
        $this->scan($staff, $event, $ticket->reference_code);
        $this->scan($staff, $event, $ticket->reference_code);
        $this->scan($staff, $event, 'EX-UNKNOWN1');
        $this->scan($staff, $event, Registration::factory()->for($event)->cancelled()->create()->reference_code);

        $this->actingAs($staff)->getJson(route('gate.attendance', ['event_id' => $event->id]))
            ->assertOk()
            ->assertJson(['data' => ['checked_in' => 1, 'duplicates' => 2, 'invalid' => 1, 'rejected' => 1, 'capacity_left' => 49]]);
    }

    public function test_a_ticket_admitted_by_another_door_mid_scan_is_reported_as_a_duplicate(): void
    {
        $event = Event::factory()->happeningNow()->create();
        $staff = User::factory()->gateStaffAt($event)->create();
        $ticket = Registration::factory()->for($event)->create();

        // Another door commits its admission right after this scan read the ticket, before this scan writes.
        $raced = false;
        Registration::retrieved(function (Registration $registration) use ($ticket, &$raced) {
            if (! $raced && $registration->id === $ticket->id) {
                $raced = true;
                DB::table('registrations')->where('id', $ticket->id)->update(['checked_in_at' => now()->subSecond()]);
            }
        });

        $this->scan($staff, $event, $ticket->reference_code)->assertJson(['result' => 'duplicate', 'authorized' => false]);
        $this->assertSame(0, CheckIn::where('result', 'admitted')->count());
        $this->assertSame(1, $event->confirmedRegistrations()->whereNotNull('checked_in_at')->count());
    }

    public function test_manual_search_shows_admission_facts_and_offers_admit_only_when_a_scan_would_admit(): void
    {
        $event = Event::factory()->happeningNow()->create();
        $staff = User::factory()->gateStaffAt($event)->create();
        $valid = Registration::factory()->for($event)->for(User::factory()->state(['first_name' => 'Jordan', 'last_name' => 'Valid']))->create();
        Registration::factory()->for($event)->cancelled()->for(User::factory()->state(['first_name' => 'Jordan', 'last_name' => 'Voided']))->create();

        $results = collect($this->actingAs($staff)->getJson(route('gate.search', ['event_id' => $event->id, 'q' => 'Jordan']))->assertOk()->json('data'))->keyBy('name');

        $this->assertTrue($results['Jordan Valid']['can_admit']);
        $this->assertSame('Valid', $results['Jordan Valid']['ticket']);
        $this->assertFalse($results['Jordan Voided']['can_admit']);
        $this->assertSame('Ticket voided', $results['Jordan Voided']['verdict']);
        $this->assertArrayNotHasKey('email', $results['Jordan Valid']);

        // Admitting from the search goes through the same scan.
        $this->scan($staff, $event, $valid->reference_code)->assertJson(['result' => 'admitted']);
    }

    public function test_every_scan_is_recorded_with_staff_device_and_result_and_staff_see_only_their_own(): void
    {
        $event = Event::factory()->happeningNow()->create();
        $north = User::factory()->gateStaffAt($event)->create();
        $south = User::factory()->gateStaffAt($event)->create();
        $mine = Registration::factory()->for($event)->create();
        $theirs = Registration::factory()->for($event)->create();

        $this->scan($north, $event, $mine->reference_code, 'North gate');
        $this->scan($north, $event, 'EX-BOGUS000', 'North gate');
        $this->scan($south, $event, $theirs->reference_code, 'South gate');

        $this->assertSame(
            [['admitted', 'North gate', $north->id], ['invalid', 'North gate', $north->id], ['admitted', 'South gate', $south->id]],
            CheckIn::orderBy('id')->get()->map(fn (CheckIn $c) => [$c->result, $c->device, $c->scanned_by])->all(),
        );
        $this->assertSame(1, AuditLog::where('action', 'checkin.refused')->count());

        $this->actingAs($north)->get(route('gate.scanner'))
            ->assertSee($mine->reference_code)
            ->assertDontSee($theirs->reference_code);
    }

    public function test_gate_staff_cannot_reach_the_catalog_or_management_and_finance_areas(): void
    {
        $event = Event::factory()->happeningNow()->create();
        $staff = User::factory()->gateStaffAt($event)->create();
        $public = Event::factory()->create();

        $this->actingAs($staff)->get(route('events.index'))->assertRedirectToRoute('gate.events');
        $this->actingAs($staff)->get(route('events.show', $public))->assertNotFound();
        $this->actingAs($staff)->get(route('events.show', $event))->assertOk();
        foreach (['manage.dashboard', 'manage.payments.index', 'manage.reports.index', 'admin.chapters.index', 'registrations.index', 'attendee.dashboard'] as $route) {
            $this->actingAs($staff)->get(route($route))->assertForbidden();
        }
        $this->actingAs($staff)->post(route('manage.events.staff.store', $event), ['staff_id' => $staff->id])->assertForbidden();
        $this->actingAs($staff)->get(route('gate.scanner'))->assertDontSee('Browse events');
    }
}
