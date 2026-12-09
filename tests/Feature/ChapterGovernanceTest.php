<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Material;
use App\Models\Registration;
use App\Models\User;
use App\Services\ChapterGovernance;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChapterGovernanceTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Paused while the regional board is re-elected.';

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    public function test_an_administrator_creates_a_chapter_and_can_assign_an_existing_manager(): void
    {
        $previous = Chapter::factory()->create(['name' => 'Old Home']);
        $manager = User::factory()->chapterManager($previous)->create();

        $this->actingAs($this->admin())->post(route('admin.chapters.store'), [
            'name' => '  East   Asia ', 'code' => 'eas', 'region' => 'East Asia', 'manager_id' => $manager->id,
        ])->assertSessionHasNoErrors();

        $chapter = Chapter::where('code', 'EAS')->firstOrFail();
        $this->assertSame('East Asia', $chapter->name);
        $this->assertSame(Chapter::ACTIVE, $chapter->status);
        $this->assertSame($chapter->id, $manager->fresh()->chapter_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chapter.created', 'subject_id' => $chapter->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chapter.manager_assigned', 'subject_id' => $chapter->id]);
    }

    public function test_names_and_codes_are_unique_whatever_the_case_and_every_field_is_validated(): void
    {
        Chapter::factory()->create(['name' => 'East Asia', 'code' => 'EAS']);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.chapters.store'), ['name' => 'east asia', 'code' => 'eas', 'region' => 'Asia'])
            ->assertSessionHasErrors(['name', 'code']);
        $this->actingAs($admin)->post(route('admin.chapters.store'), ['name' => '123', 'code' => '1AB', 'region' => '42'])
            ->assertSessionHasErrors(['name', 'code', 'region']);
        $this->actingAs($admin)->post(route('admin.chapters.store'), [
            'name' => 'North Asia', 'code' => 'NAS', 'region' => 'Asia', 'manager_id' => User::factory()->create()->id,
        ])->assertSessionHasErrors('manager_id');

        $this->assertSame(1, Chapter::count());
    }

    public function test_editing_a_chapter_keeps_every_linked_record_and_logs_old_and_new_values(): void
    {
        $chapter = Chapter::factory()->create(['name' => 'East Asia', 'code' => 'EAS']);
        $event = Event::factory()->for($chapter)->create();
        Registration::factory()->for($event)->count(3)->create();
        $manager = User::factory()->chapterManager($chapter)->create();

        $this->actingAs($this->admin())->put(route('admin.chapters.update', $chapter), [
            'name' => 'East Asia Pacific', 'code' => 'EAP', 'region' => $chapter->region,
        ])->assertSessionHas('success');

        $this->assertSame($chapter->id, $event->fresh()->chapter_id);
        $this->assertSame($chapter->id, $manager->fresh()->chapter_id);
        $this->assertSame(3, $chapter->registrations()->count());
        $entry = AuditLog::where('action', 'chapter.updated')->sole();
        $this->assertSame(['name' => 'East Asia', 'code' => 'EAS'], $entry->old_values);
        $this->assertSame(['name' => 'East Asia Pacific', 'code' => 'EAP'], $entry->new_values);
    }

    public function test_deactivation_needs_a_reason_keeps_existing_events_and_stops_new_work(): void
    {
        $chapter = Chapter::factory()->create();
        $upcoming = Event::factory()->for($chapter)->create();
        Registration::factory()->for($upcoming)->create();
        $draft = Event::factory()->for($chapter)->draft()->create();
        $manager = User::factory()->chapterManager($chapter)->create();
        $gate = User::factory()->gateStaff($chapter)->create();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.chapters.transition', [$chapter, 'deactivate']))->assertSessionHasErrors('status_reason');
        $this->actingAs($admin)->post(route('admin.chapters.transition', [$chapter, 'deactivate']), ['status_reason' => self::REASON])
            ->assertSessionHas('success');

        $chapter->refresh();
        $this->assertSame(Chapter::INACTIVE, $chapter->status);
        $this->assertSame(self::REASON, $chapter->status_reason);
        $this->assertSame('published', $upcoming->fresh()->status);
        $this->assertSame(1, $upcoming->registrations()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'chapter.deactivated', 'subject_id' => $chapter->id]);

        $this->actingAs($manager)->get(route('manage.events.create'))->assertRedirect(route('manage.events.index'));
        $this->actingAs($admin)->post(route('manage.events.store'), Event::factory()->for($chapter)->make()->only([
            'chapter_id', 'title', 'type', 'description', 'venue', 'city', 'starts_at', 'ends_at', 'registration_opens_at', 'registration_closes_at', 'capacity', 'ticket_price',
        ]))->assertSessionHasErrors('chapter_id');
        $this->actingAs($manager)->post(route('manage.events.lifecycle', [$draft, 'publish']))->assertSessionHas('error');
        $this->actingAs($manager)->post(route('manage.events.staff.store', $upcoming), ['staff_id' => $gate->id])->assertSessionHas('error');
        $this->actingAs($admin)->post(route('admin.invitations.store'), [
            'first_name' => 'Nia', 'last_name' => 'Cole', 'email' => 'nia@example.com', 'role' => User::ROLE_GATE, 'chapter_id' => $chapter->id,
        ])->assertSessionHasErrors('chapter_id');
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertFalse($upcoming->staff()->exists());

        $this->actingAs($admin)->post(route('admin.chapters.transition', [$chapter, 'reactivate']))->assertSessionHas('success');
        $this->assertSame(Chapter::ACTIVE, $chapter->fresh()->status);
    }

    public function test_a_chapter_cannot_be_deactivated_or_archived_while_an_event_is_running(): void
    {
        $chapter = Chapter::factory()->create();
        Event::factory()->for($chapter)->happeningNow()->create();
        $admin = $this->admin();

        foreach (['deactivate', 'archive'] as $action) {
            $this->actingAs($admin)->post(route('admin.chapters.transition', [$chapter, $action]), ['status_reason' => self::REASON])
                ->assertSessionHasErrors('action');
        }

        $this->assertSame(Chapter::ACTIVE, $chapter->fresh()->status);
    }

    public function test_archiving_keeps_the_history_and_makes_the_chapter_read_only_until_restored(): void
    {
        $chapter = Chapter::factory()->create();
        $past = Event::factory()->for($chapter)->ended()->create();
        Registration::factory()->for($past)->checkedIn()->count(2)->create();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.chapters.transition', [$chapter, 'archive']), ['status_reason' => 'Merged into the neighbouring chapter.'])
            ->assertSessionHas('success');

        $this->assertSame(Chapter::ARCHIVED, $chapter->fresh()->status);
        $this->assertSame(2, $chapter->registrations()->whereNotNull('checked_in_at')->count());
        $this->actingAs($admin)->get(route('admin.chapters.show', $chapter))->assertOk()->assertSee('Merged into the neighbouring chapter.');
        $this->actingAs($admin)->put(route('admin.chapters.update', $chapter), ['name' => 'Renamed', 'code' => 'REN', 'region' => 'Asia'])
            ->assertSessionHas('error');
        $this->actingAs($admin)->put(route('manage.events.update', $past), ['title' => 'Changed'])->assertSessionHas('error');
        $this->assertNotSame('Renamed', $chapter->fresh()->name);

        $this->actingAs($admin)->post(route('admin.chapters.transition', [$chapter, 'restore']))->assertSessionHas('success');
        $this->assertSame(Chapter::INACTIVE, $chapter->fresh()->status);
    }

    public function test_a_chapter_with_upcoming_or_draft_events_cannot_be_archived(): void
    {
        $withUpcoming = Chapter::factory()->create();
        Event::factory()->for($withUpcoming)->create();
        $withDraft = Chapter::factory()->create();
        Event::factory()->for($withDraft)->draft()->create();
        $admin = $this->admin();

        foreach ([$withUpcoming, $withDraft] as $chapter) {
            $this->actingAs($admin)->post(route('admin.chapters.transition', [$chapter, 'archive']), ['status_reason' => self::REASON])
                ->assertSessionHasErrors('action');
            $this->assertSame(Chapter::ACTIVE, $chapter->fresh()->status);
        }
    }

    public function test_deletion_is_refused_and_logged_while_the_chapter_has_events(): void
    {
        $chapter = Chapter::factory()->create();
        Event::factory()->for($chapter)->draft()->create();

        $this->actingAs($this->admin())->delete(route('admin.chapters.destroy', $chapter))->assertSessionHas('error');

        $this->assertModelExists($chapter);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chapter.delete_refused', 'status' => AuditLog::FAILED, 'subject_id' => $chapter->id]);
    }

    public function test_the_dependency_check_names_registrations_tickets_attendance_certificates_documents_and_payments(): void
    {
        $chapter = Chapter::factory()->create();
        $event = Event::factory()->for($chapter)->ended()->create();
        $attended = Registration::factory()->for($event)->checkedIn()->create();
        Registration::factory()->for($event)->cancelled()->create(['amount_paid' => 0]);
        CheckIn::factory()->create(['event_id' => $event->id, 'registration_id' => $attended->id]);
        Material::factory()->for($event)->create();
        $governance = app(ChapterGovernance::class);

        $counts = $governance->dependencies($chapter);
        $blockers = implode(' ', $governance->deletionBlockers($counts));

        $this->assertSame(['registrations' => 2, 'tickets' => 1, 'check_ins' => 1, 'certificates' => 1, 'materials' => 1, 'financial_records' => 1],
            array_intersect_key($counts, array_flip(['registrations', 'tickets', 'check_ins', 'certificates', 'materials', 'financial_records'])));
        foreach (['2 registrations', '1 valid ticket', 'attendance records', '1 certificate', '1 uploaded document', '1 paid registration'] as $phrase) {
            $this->assertStringContainsString($phrase, $blockers);
        }
    }

    public function test_deletion_is_refused_while_accounts_or_managers_are_assigned(): void
    {
        $chapter = Chapter::factory()->create();
        User::factory()->chapterManager($chapter)->deactivated()->create();

        $this->actingAs($this->admin())->delete(route('admin.chapters.destroy', $chapter))->assertSessionHas('error');

        $this->assertModelExists($chapter);
        $this->assertStringContainsString('1 chapter manager', implode(' ', app(ChapterGovernance::class)->deletionBlockers(app(ChapterGovernance::class)->dependencies($chapter))));
    }

    public function test_deletion_is_refused_when_the_audit_log_holds_history_of_its_events(): void
    {
        $chapter = Chapter::factory()->create();
        $admin = $this->admin();
        $draft = Event::factory()->for($chapter)->draft()->create();
        AuditLog::record('event.created', 'Created event', $admin, subject: $draft, new: ['chapter_id' => (string) $chapter->id]);
        $this->actingAs($admin)->delete(route('manage.events.destroy', $draft))->assertSessionHas('success');

        $this->actingAs($admin)->delete(route('admin.chapters.destroy', $chapter))->assertSessionHas('error');

        $this->assertModelExists($chapter);
    }

    public function test_a_genuinely_empty_chapter_is_deleted_and_the_deletion_is_logged(): void
    {
        $chapter = Chapter::factory()->create(['name' => 'Created By Mistake']);

        $this->actingAs($this->admin())->delete(route('admin.chapters.destroy', $chapter))
            ->assertRedirect(route('admin.chapters.index'))
            ->assertSessionHas('success');

        $this->assertModelMissing($chapter);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chapter.deleted', 'subject_label' => 'Created By Mistake']);
    }

    public function test_the_database_itself_refuses_to_delete_a_chapter_that_events_point_at(): void
    {
        $event = Event::factory()->create();

        $this->expectException(QueryException::class);
        $event->chapter->delete();
    }

    public function test_only_administrators_can_manage_chapters(): void
    {
        $chapter = Chapter::factory()->create();
        $manager = User::factory()->chapterManager($chapter)->create();

        foreach ([$manager, User::factory()->create()] as $user) {
            $this->actingAs($user)->get(route('admin.chapters.index'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.chapters.show', $chapter))->assertForbidden();
            $this->actingAs($user)->post(route('admin.chapters.store'), ['name' => 'Rogue', 'code' => 'RGE', 'region' => 'Asia'])->assertForbidden();
            $this->actingAs($user)->put(route('admin.chapters.update', $chapter), ['name' => 'Rogue', 'code' => 'RGE', 'region' => 'Asia'])->assertForbidden();
            $this->actingAs($user)->post(route('admin.chapters.transition', [$chapter, 'deactivate']), ['status_reason' => self::REASON])->assertForbidden();
            $this->actingAs($user)->post(route('admin.chapters.managers.store', $chapter), ['manager_id' => $manager->id])->assertForbidden();
            $this->actingAs($user)->delete(route('admin.chapters.destroy', $chapter))->assertForbidden();
        }

        $this->assertSame(Chapter::ACTIVE, $chapter->fresh()->status);
        $this->assertModelExists($chapter);
    }

    public function test_managers_are_assigned_only_from_active_chapter_manager_accounts_and_never_to_an_inactive_chapter(): void
    {
        $chapter = Chapter::factory()->create();
        $elsewhere = User::factory()->chapterManager(Chapter::factory()->create())->create();
        $attendee = User::factory()->create();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.chapters.managers.store', $chapter), ['manager_id' => $attendee->id])->assertSessionHasErrors('manager_id');
        $this->actingAs($admin)->post(route('admin.chapters.managers.store', $chapter), ['manager_id' => $elsewhere->id])->assertSessionHas('success');
        $this->assertSame($chapter->id, $elsewhere->fresh()->chapter_id);

        $inactive = Chapter::factory()->inactive()->create();
        $this->actingAs($admin)->post(route('admin.chapters.managers.store', $inactive), ['manager_id' => $elsewhere->id])->assertSessionHasErrors('manager_id');
        $this->assertSame($chapter->id, $elsewhere->fresh()->chapter_id);
    }

    public function test_the_list_filters_by_status_region_and_search_and_the_details_page_shows_real_counts(): void
    {
        $active = Chapter::factory()->create(['name' => 'East Asia', 'code' => 'EAS', 'region' => 'Asia']);
        Chapter::factory()->inactive()->create(['name' => 'Nordic', 'code' => 'NOR', 'region' => 'Europe']);
        Registration::factory()->for(Event::factory()->for($active))->count(3)->create();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.chapters.index', ['status' => 'inactive']))->assertSee('Nordic')->assertDontSee('East Asia');
        $this->actingAs($admin)->get(route('admin.chapters.index', ['region' => 'Asia']))->assertSee('East Asia')->assertDontSee('Nordic');
        $this->actingAs($admin)->get(route('admin.chapters.index', ['q' => 'nor']))->assertSee('Nordic')->assertDontSee('East Asia');
        $this->actingAs($admin)->get(route('admin.chapters.show', $active))
            ->assertOk()
            ->assertSeeInOrder(['Registrations', '3', 'Valid tickets', '3'])
            ->assertSee('Delete permanently')
            ->assertSee('It has 1 event');
    }
}
