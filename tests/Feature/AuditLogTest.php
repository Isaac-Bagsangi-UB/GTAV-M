<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_administrators_can_open_view_or_export_the_log_and_refusals_are_recorded(): void
    {
        $manager = User::factory()->chapterManager(Chapter::factory()->create())->create();
        $entry = AuditLog::record('auth.login', 'Someone signed in');

        $this->actingAs($manager)->get(route('admin.audit-log'))->assertForbidden();
        $this->actingAs($manager)->get(route('admin.audit-log.show', $entry))->assertForbidden();
        $this->actingAs($manager)->get(route('admin.audit-log.export'))->assertForbidden();

        $this->assertSame(3, AuditLog::where('action', 'access.denied')->where('status', AuditLog::DENIED)->where('user_id', $manager->id)->count());

        auth()->logout();
        $this->get(route('admin.audit-log'))->assertRedirectToRoute('login');
    }

    public function test_summary_cards_count_the_recorded_activities(): void
    {
        $admin = User::factory()->admin()->create();
        AuditLog::record('event.created', 'Created an event', $admin);
        AuditLog::record('report.generated', 'Generated a report', $admin);
        AuditLog::record('checkin.refused', 'Refused a used ticket', $admin, AuditLog::FAILED);
        AuditLog::record('auth.login_failed', 'Failed sign-in for x@example.com', status: AuditLog::FAILED);
        AuditLog::record('access.denied', 'Refused GET /admin/users', status: AuditLog::DENIED);

        $this->actingAs($admin)->get(route('admin.audit-log'))
            ->assertOk()
            ->assertSeeInOrder([
                'Total Activities', '5',
                'Successful Activities', '2',
                'Failed Activities', '3', '2 failed · 1 denied',
                'Security Events', '2', '1 failed sign-ins · 1 access denied',
            ]);
    }

    public function test_filters_and_search_narrow_the_list(): void
    {
        $admin = User::factory()->admin()->create(['first_name' => 'Ada', 'last_name' => 'Admin']);
        $speaker = User::factory()->speaker()->create(['first_name' => 'Sam', 'last_name' => 'Speaker']);
        $event = Event::factory()->create(['title' => 'Lisbon Trade Expo']);

        $this->travelTo(now()->subDays(10));
        $old = AuditLog::record('event.created', 'Created the old event', $admin);
        $this->travelBack();
        $upload = AuditLog::record('material.uploaded', 'Uploaded slides', $speaker, subject: $event);
        $failed = AuditLog::record('auth.login_failed', 'Failed sign-in for nobody@example.com', status: AuditLog::FAILED);

        $listed = fn (array $query) => $this->actingAs($admin)->get(route('admin.audit-log', $query))->assertOk()
            ->viewData('logs')->pluck('id')->all();

        $this->assertSame([$failed->id, $upload->id], $listed(['from' => now()->subDay()->format('Y-m-d')]));
        $this->assertSame([$old->id], $listed(['to' => now()->subDays(5)->format('Y-m-d')]));
        $this->assertSame([$upload->id], $listed(['user' => $speaker->id]));
        $this->assertSame([$upload->id], $listed(['role' => User::ROLE_SPEAKER]));
        $this->assertSame([$failed->id], $listed(['role' => 'guest']));
        $this->assertSame([$upload->id], $listed(['module' => 'document']));
        $this->assertSame([$old->id], $listed(['action' => 'event.created']));
        $this->assertSame([$failed->id], $listed(['status' => AuditLog::FAILED]));
        $this->assertSame([$failed->id], $listed(['security' => 1]));
        $this->assertSame([$upload->id], $listed(['q' => 'Sam Speaker']));
        $this->assertSame([$failed->id], $listed(['q' => 'failed sign-in']));
        $this->assertSame([$upload->id], $listed(['q' => 'Lisbon']));
    }

    public function test_invalid_filters_are_ignored_and_named(): void
    {
        $admin = User::factory()->admin()->create();
        AuditLog::record('auth.login', 'Signed in', $admin);

        $this->actingAs($admin)->get(route('admin.audit-log', ['from' => 'yesterday', 'status' => 'exploded']))
            ->assertOk()
            ->assertSee('Some filters were not valid and were ignored: from, status.')
            ->assertSee('Signed in');
    }

    public function test_an_empty_result_explains_itself(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.audit-log', ['q' => 'nothing like this']))
            ->assertOk()
            ->assertSee('No activity matches these filters.');
    }

    public function test_the_details_show_previous_and_new_values_side_by_side(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->create(['title' => 'Oslo Ports Summit']);
        $entry = AuditLog::record('event.updated', 'Updated event', $admin, subject: $event, old: ['capacity' => 120], new: ['capacity' => 80]);

        $this->actingAs($admin)
            ->get(route('admin.audit-log.show', $entry), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertDontSee('<html', false)
            ->assertSeeInOrder(['#'.$entry->id, 'Global Event Administrator', 'Updated event', 'Event Management', 'Event #'.$event->id.' · Oslo Ports Summit'])
            ->assertSeeInOrder(['Previous value', 'New value', 'Capacity', '120', '80']);

        $this->actingAs($admin)->get(route('admin.audit-log.show', $entry))
            ->assertOk()
            ->assertSee('<html', false)
            ->assertSee('Oslo Ports Summit');
    }

    public function test_the_export_is_a_filtered_csv_that_cannot_run_formulas_and_is_itself_recorded(): void
    {
        $admin = User::factory()->admin()->create();
        AuditLog::record('report.generated', '=HYPERLINK("http://evil.test")', $admin);
        AuditLog::record('auth.login_failed', 'Failed sign-in', status: AuditLog::FAILED);

        $response = $this->actingAs($admin)->get(route('admin.audit-log.export', ['status' => AuditLog::SUCCESS]));

        $response->assertOk()->assertDownload();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('ID,"Date and time', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('Failed sign-in', $csv);
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'audit.exported', 'user_id' => $admin->id, 'module' => 'system']);
    }

    public function test_entries_cannot_be_changed_or_deleted(): void
    {
        $entry = AuditLog::record('auth.login', 'Signed in');

        try {
            $entry->update(['description' => 'Tampered']);
            $this->fail('An audit entry was changed.');
        } catch (LogicException) {
        }

        try {
            $entry->delete();
            $this->fail('An audit entry was deleted.');
        } catch (LogicException) {
        }

        $this->assertSame('Signed in', $entry->fresh()->description);
    }

    public function test_passwords_and_tokens_are_never_stored(): void
    {
        $entry = AuditLog::record('user.updated', 'Changed', old: ['password' => 'old-secret', 'role' => 'attendee'], new: [
            'password' => 'new-secret', 'remember_token' => 'abc', 'nested' => ['api_token' => 'xyz'], 'role' => 'speaker',
        ]);

        $stored = $entry->fresh();
        $this->assertSame(['password' => '[hidden]', 'role' => 'attendee'], $stored->old_values);
        $this->assertSame(['password' => '[hidden]', 'remember_token' => '[hidden]', 'nested' => ['api_token' => '[hidden]'], 'role' => 'speaker'], $stored->new_values);
    }

    public function test_entries_older_than_the_retention_period_are_pruned(): void
    {
        config(['audit.retention_days' => 30]);
        $this->travelTo(now()->subDays(31));
        AuditLog::record('auth.login', 'Too old');
        $this->travelBack();
        AuditLog::record('auth.login', 'Recent');

        $this->artisan('model:prune', ['--model' => [AuditLog::class]])->assertSuccessful();

        $this->assertSame(['Recent'], AuditLog::pluck('description')->all());
    }

    public function test_sign_in_outcomes_are_recorded_with_their_status(): void
    {
        $user = User::factory()->create();
        $blocked = User::factory()->deactivated()->create();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong-password']);
        $this->post(route('login'), ['email' => $blocked->email, 'password' => 'password']);

        $this->assertDatabaseHas(AuditLog::class, ['action' => 'auth.login_failed', 'status' => AuditLog::FAILED, 'module' => 'auth', 'user_id' => null]);
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'auth.login_blocked', 'status' => AuditLog::DENIED, 'user_id' => $blocked->id]);
        $this->assertStringNotContainsString('wrong-password', AuditLog::pluck('description')->implode(' '));
    }

    public function test_an_event_change_records_the_previous_and_new_capacity(): void
    {
        $event = Event::factory()->capacity(120)->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();

        $this->actingAs($manager)->put(route('manage.events.update', $event), [
            'chapter_id' => $event->chapter_id,
            'title' => $event->title,
            'type' => $event->type,
            'venue' => $event->venue,
            'starts_at' => $event->starts_at->format('Y-m-d\TH:i'),
            'ends_at' => $event->ends_at->format('Y-m-d\TH:i'),
            'registration_opens_at' => $event->registration_opens_at->format('Y-m-d\TH:i'),
            'registration_closes_at' => $event->registration_closes_at->format('Y-m-d\TH:i'),
            'capacity' => 80,
            'ticket_price' => $event->ticket_price,
            'status' => $event->status,
        ])->assertSessionHasNoErrors();

        $entry = AuditLog::where('action', 'event.updated')->sole();
        $this->assertSame($manager->id, $entry->user_id);
        $this->assertSame(User::ROLE_MANAGER, $entry->user_role);
        $this->assertSame(['Event', $event->id], [$entry->subject_type, $entry->subject_id]);
        $this->assertSame(120, $entry->old_values['capacity']);
        $this->assertSame(80, $entry->new_values['capacity']);
    }

    public function test_gate_scans_record_admissions_and_refusals(): void
    {
        $registration = Registration::factory()->for(Event::factory()->happeningNow())->create();
        $staff = User::factory()->gateStaffAt($registration->event)->create();

        $this->actingAs($staff)->postJson(route('gate.scan'), ['event_id' => $registration->event_id, 'code' => $registration->reference_code])->assertOk();
        $this->actingAs($staff)->postJson(route('gate.scan'), ['event_id' => $registration->event_id, 'code' => $registration->reference_code])->assertOk();

        $this->assertSame(
            [['checkin.admitted', AuditLog::SUCCESS], ['checkin.refused', AuditLog::FAILED]],
            AuditLog::where('module', 'checkin')->orderBy('id')->get()->map(fn (AuditLog $log) => [$log->action, $log->status])->all()
        );
    }

    public function test_downloading_an_entry_pass_is_recorded(): void
    {
        $registration = Registration::factory()->create();

        $this->actingAs($registration->user)->get(route('registrations.pass', $registration))->assertOk();

        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'pass.downloaded', 'module' => 'registration', 'user_id' => $registration->user_id,
            'subject_type' => 'Registration', 'subject_id' => $registration->id,
        ]);
    }
}
