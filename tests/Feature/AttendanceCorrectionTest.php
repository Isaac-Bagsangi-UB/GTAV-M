<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\RegistrationCorrection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An event's managers correct attendance by hand (a missed scan, or an admission recorded by mistake). The gate scans
 * stay untouched, and each correction keeps the earlier value, the reason and who made it.
 */
class AttendanceCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = Event::factory()->ended()->create();
        $this->manager = User::factory()->chapterManager($this->event->chapter)->create();
    }

    public function test_a_missed_scan_is_recorded_with_its_reason_and_unlocks_the_certificate(): void
    {
        $ticket = Registration::factory()->for($this->event)->create();
        $arrival = $this->event->starts_at->copy()->addMinutes(20);

        $this->actingAs($this->manager)->post(route('manage.events.attendance.correct', [$this->event, $ticket]), [
            'attended' => 1, 'attended_at' => $arrival->format('Y-m-d\TH:i'), 'reason' => 'The side-door scanner was offline.',
        ])->assertSessionHas('success');

        $this->assertSame($arrival->format('Y-m-d H:i'), $ticket->fresh()->checked_in_at->format('Y-m-d H:i'));
        $correction = $ticket->corrections()->sole();
        $this->assertSame(RegistrationCorrection::ATTENDANCE, $correction->kind);
        $this->assertSame(['checked_in_at' => null], $correction->old);
        $this->assertSame($this->manager->id, $correction->corrected_by);
        $this->assertSame(1, AuditLog::where('action', 'attendance.corrected')->count());
        $this->assertSame(0, CheckIn::count(), 'no gate scan is invented');

        $this->actingAs($ticket->user)->get(route('registrations.certificate', $ticket))->assertOk();
    }

    public function test_removing_a_mistaken_admission_keeps_the_gate_scan_and_the_original_time(): void
    {
        $ticket = Registration::factory()->for($this->event)->checkedIn()->create();
        $scan = CheckIn::factory()->create(['registration_id' => $ticket->id, 'event_id' => $this->event->id, 'result' => 'admitted']);
        $scannedAt = $ticket->checked_in_at->toDateTimeString();

        $this->actingAs($this->manager)->post(route('manage.events.attendance.correct', [$this->event, $ticket]), [
            'attended' => 0, 'reason' => 'Scanned by mistake; the attendee never came in.',
        ])->assertSessionHas('success');

        $this->assertNull($ticket->fresh()->checked_in_at);
        $this->assertSame(['checked_in_at' => $scannedAt], $ticket->corrections()->sole()->old);
        $this->assertModelExists($scan);
        $this->actingAs($this->manager)->get(route('manage.events.show', $this->event))
            ->assertOk()->assertSee('Corrected by hand')->assertSee('Scanned by mistake; the attendee never came in.');
    }

    public function test_corrections_are_refused_when_they_would_be_wrong(): void
    {
        $future = Event::factory()->create(['chapter_id' => $this->event->chapter_id]);
        $notStarted = Registration::factory()->for($future)->create();
        $inside = Registration::factory()->for($this->event)->checkedIn()->create();
        $cancelledTicket = Registration::factory()->for($this->event)->cancelled()->create();
        $ticket = Registration::factory()->for($this->event)->create();
        $reason = ['reason' => 'Correcting the record'];
        $at = fn (Event $e) => ['attended_at' => $e->starts_at->copy()->addHour()->format('Y-m-d\TH:i')];

        $this->actingAs($this->manager)->post(route('manage.events.attendance.correct', [$future, $notStarted]), ['attended' => 1] + $at($future) + $reason)
            ->assertSessionHas('error', 'Attendance can be corrected once the event has started.');
        $this->actingAs($this->manager)->post(route('manage.events.attendance.correct', [$this->event, $inside]), ['attended' => 1] + $at($this->event) + $reason)
            ->assertSessionHas('error');
        $this->actingAs($this->manager)->post(route('manage.events.attendance.correct', [$this->event, $cancelledTicket]), ['attended' => 1] + $at($this->event) + $reason)
            ->assertSessionHas('error', 'Only a valid ticket can be marked as attended.');
        $this->actingAs($this->manager)->post(route('manage.events.attendance.correct', [$this->event, $ticket]), [
            'attended' => 1, 'attended_at' => $this->event->starts_at->copy()->subDay()->format('Y-m-d\TH:i'),
        ] + $reason)->assertSessionHas('error');
        $this->actingAs($this->manager)->post(route('manage.events.attendance.correct', [$this->event, $ticket]), ['attended' => 1] + $at($this->event))
            ->assertSessionHasErrors('reason');

        $this->assertSame(0, RegistrationCorrection::count());
        $this->assertNull($ticket->fresh()->checked_in_at);
    }

    public function test_only_the_events_managers_and_administrators_correct_attendance(): void
    {
        $ticket = Registration::factory()->for($this->event)->create();
        $input = ['attended' => 1, 'attended_at' => $this->event->starts_at->copy()->addHour()->format('Y-m-d\TH:i'), 'reason' => 'Missed at the gate'];

        foreach ([
            User::factory()->gateStaffAt($this->event)->create(),
            User::factory()->chapterManager(Event::factory()->create()->chapter)->create(),
            $ticket->user,
        ] as $outsider) {
            $this->actingAs($outsider)->post(route('manage.events.attendance.correct', [$this->event, $ticket]), $input)->assertForbidden();
        }
        // A ticket from another event cannot be corrected through this event's address.
        $elsewhere = Registration::factory()->create();
        $this->actingAs($this->manager)->post(route('manage.events.attendance.correct', [$this->event, $elsewhere]), $input)->assertNotFound();
        $this->assertNull($ticket->fresh()->checked_in_at);

        $this->actingAs(User::factory()->admin()->create())->post(route('manage.events.attendance.correct', [$this->event, $ticket]), $input)->assertSessionHas('success');
        $this->assertNotNull($ticket->fresh()->checked_in_at);
    }
}
