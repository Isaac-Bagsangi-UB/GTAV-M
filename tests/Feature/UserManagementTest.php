<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\DuplicateReview;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> */
    private function registration(string $email): array
    {
        return [
            'role' => User::ROLE_ATTENDEE, 'first_name' => 'Elena', 'last_name' => 'Marquez', 'email' => $email,
            'company' => 'Harbor Freight Co', 'password' => 'Str0ng-Passw0rd!', 'password_confirmation' => 'Str0ng-Passw0rd!', 'terms' => '1',
        ];
    }

    public function test_an_email_already_registered_in_any_letter_case_cannot_register_again(): void
    {
        User::factory()->create(['email' => 'elena@example.com']);

        $this->post('/register', $this->registration('elena@example.com'))->assertSessionHasErrors('email');
        $this->post('/register', $this->registration('  ELENA@Example.COM '))->assertSessionHasErrors('email');

        $this->assertSame(1, User::count());
    }

    public function test_emails_are_stored_trimmed_and_lowercase_and_sign_in_ignores_case(): void
    {
        $this->post('/register', $this->registration(' Elena.Marquez@Example.com '))->assertRedirect();
        auth()->logout();

        $user = User::sole();
        $this->assertSame('elena.marquez@example.com', $user->email);

        $this->post(route('login'), ['email' => 'ELENA.MARQUEZ@example.com', 'password' => 'Str0ng-Passw0rd!'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_registration_that_loses_a_race_for_the_same_email_gets_a_validation_error(): void
    {
        // Another request saves the same address between the validation check and this insert.
        User::creating(function (User $user): void {
            DB::table('users')->insert([
                'first_name' => 'Other', 'last_name' => 'Request', 'email' => $user->email, 'password' => 'x',
                'role' => User::ROLE_ATTENDEE, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->post('/register', $this->registration('race@example.com'))->assertSessionHasErrors(['email' => 'The email has already been taken.']);

        $this->assertSame(1, User::where('email', 'race@example.com')->count());
        $this->assertGuest();
    }

    public function test_the_same_name_alone_is_not_flagged_as_a_duplicate(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos', 'email' => 'maria.santos@alpha.com', 'company' => 'Alpha', 'phone' => null]);
        User::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos', 'email' => 'msantos77@beta.org', 'company' => 'Beta', 'phone' => null]);

        $this->actingAs($admin)->get(route('admin.users.duplicates'))
            ->assertOk()
            ->assertSee('No accounts need review.')
            ->assertDontSee('maria.santos@alpha.com');
    }

    public function test_a_matching_name_with_a_similar_email_is_flagged_with_its_reasons(): void
    {
        $admin = User::factory()->admin()->create();
        $first = User::factory()->create(['first_name' => 'Jenny', 'last_name' => 'Asas', 'email' => '20247546@school.edu', 'company' => 'A', 'phone' => null]);
        $second = User::factory()->create(['first_name' => 'JENNY', 'last_name' => 'ASAS', 'email' => '20247547@school.edu', 'company' => 'B', 'phone' => null]);
        $dotted = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Cruz', 'email' => 'ana.cruz@example.com', 'company' => 'C', 'phone' => null]);
        User::factory()->create(['first_name' => 'Cruz', 'last_name' => 'Ana', 'email' => 'anacruz@example.com', 'company' => 'D', 'phone' => null]);

        $this->actingAs($admin)->get(route('admin.users.duplicates'))
            ->assertOk()
            ->assertSee('The same name (Jenny Asas and JENNY ASAS)')
            ->assertSee('Nearly the same email address (20247546@school.edu and 20247547@school.edu)')
            ->assertSee('ana.cruz@example.com')
            ->assertSee(route('admin.users.duplicates.compare', [$first, $second]));

        $this->actingAs($admin)->get(route('admin.users.show', $dotted))->assertSee('This account may be a duplicate.');
        $this->assertTrue($second->fresh()->isActive());
    }

    public function test_reviewing_a_duplicate_records_the_decision_and_can_only_deactivate(): void
    {
        $admin = User::factory()->admin()->create();
        $keep = User::factory()->create(['first_name' => 'Jenny', 'last_name' => 'Asas', 'email' => '20247546@school.edu', 'phone' => '0917 555 0101']);
        $extra = User::factory()->create(['first_name' => 'Jenny', 'last_name' => 'Asas', 'email' => '20247547@school.edu', 'phone' => '09175550101']);
        Registration::factory()->for($extra)->create();

        $this->actingAs($admin)->get(route('admin.users.duplicates.compare', [$extra, $keep]))
            ->assertOk()
            ->assertSee('The same phone number')
            ->assertSee('Merging accounts is not supported');

        $this->actingAs($admin)->post(route('admin.users.duplicates.review', [$keep, $extra]), [
            'decision' => DuplicateReview::SEPARATE, 'note' => 'Different people', 'deactivate_id' => $extra->id,
        ])->assertSessionHasErrors('deactivate_id');
        $this->assertSame(0, DuplicateReview::count());

        $this->actingAs($admin)->post(route('admin.users.duplicates.review', [$keep, $extra]), [
            'decision' => DuplicateReview::CONFIRMED, 'note' => 'Confirmed by phone: a typo in the student number', 'deactivate_id' => $extra->id,
        ])->assertSessionHas('success');

        $this->assertSame(DuplicateReview::CONFIRMED, DuplicateReview::sole()->decision);
        $this->assertTrue($extra->fresh()->isDeactivated());
        $this->assertStringContainsString('Duplicate of account #'.$keep->id, $extra->fresh()->status_reason);
        $this->assertTrue($keep->fresh()->isActive());
        $this->assertSame(1, $extra->registrations()->count());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'user.duplicate_reviewed', 'user_id' => $admin->id]);
        $this->actingAs($admin)->get(route('admin.users.duplicates', ['view' => DuplicateReview::CONFIRMED]))->assertSee('20247547@school.edu');
        $this->actingAs($admin)->get(route('admin.users.duplicates'))->assertSee('No accounts need review.');
    }

    public function test_marking_a_pair_as_separate_people_removes_it_from_review(): void
    {
        $admin = User::factory()->admin()->create();
        $first = User::factory()->create(['first_name' => 'Jo', 'last_name' => 'Lim', 'email' => 'jo.lim@a.com', 'company' => 'Same Co']);
        $second = User::factory()->create(['first_name' => 'Jo', 'last_name' => 'Lim', 'email' => 'lim.jo@b.com', 'company' => 'Same Co']);

        $this->actingAs($admin)->post(route('admin.users.duplicates.review', [$first, $second]), [
            'decision' => DuplicateReview::SEPARATE, 'note' => 'Father and son, both at Same Co',
        ])->assertSessionHas('success');

        $this->actingAs($admin)->get(route('admin.users.duplicates'))->assertSee('No accounts need review.');
        $this->actingAs($admin)->get(route('admin.users.duplicates', ['view' => DuplicateReview::SEPARATE]))->assertSee('Father and son, both at Same Co');
        $this->assertTrue($first->fresh()->isActive() && $second->fresh()->isActive());
    }

    public function test_access_changes_need_a_valid_chapter_and_a_reason(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $inactive = Chapter::factory()->inactive()->create();

        $this->actingAs($admin)->put(route('admin.users.update', $user), ['role' => User::ROLE_GATE, 'chapter_id' => null, 'reason' => 'Gate team'])
            ->assertSessionHasErrors('chapter_id');
        $this->actingAs($admin)->put(route('admin.users.update', $user), ['role' => User::ROLE_GATE, 'chapter_id' => $inactive->id, 'reason' => 'Gate team'])
            ->assertSessionHasErrors('chapter_id');
        $this->actingAs($admin)->put(route('admin.users.update', $user), ['role' => User::ROLE_ADMIN])
            ->assertSessionHasErrors('reason');

        $this->assertSame(User::ROLE_ATTENDEE, $user->fresh()->role);
    }

    public function test_moving_to_a_role_without_a_chapter_clears_the_chapter(): void
    {
        $admin = User::factory()->admin()->create();
        $gate = User::factory()->gateStaff(Chapter::factory()->create())->create();
        $inactive = Chapter::factory()->inactive()->create();

        $this->actingAs($admin)->put(route('admin.users.update', $gate), ['role' => User::ROLE_SPEAKER, 'chapter_id' => $inactive->id, 'reason' => 'Now presents sessions'])
            ->assertSessionHasNoErrors();

        $this->assertSame(User::ROLE_SPEAKER, $gate->fresh()->role);
        $this->assertNull($gate->fresh()->chapter_id);
    }

    public function test_each_row_offers_only_the_actions_its_status_allows_in_one_menu(): void
    {
        $admin = User::factory()->admin()->create();
        $active = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Active']);
        $suspended = User::factory()->suspended()->create();

        $this->actingAs($admin)->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('aria-label="More actions for Ana Active (#'.$active->id.')"', false)
            ->assertSee('data-dialog-open="suspend-'.$active->id.'"', false)
            ->assertSee('data-dialog-open="deactivate-'.$active->id.'"', false)
            ->assertSee('<dialog class="dialog reason-dialog" id="suspend-'.$active->id.'"', false)
            ->assertDontSee('data-dialog-open="suspend-'.$suspended->id.'"', false)
            ->assertSee(route('admin.users.reactivate', $suspended))
            ->assertDontSee(route('admin.users.reactivate', $active))
            ->assertDontSee('data-dialog-open="suspend-'.$admin->id.'"', false)
            ->assertDontSee('data-dialog-open="deactivate-'.$admin->id.'"', false);
    }

    public function test_role_changes_cannot_escalate_privileges_or_remove_the_last_administrator(): void
    {
        $chapter = Chapter::factory()->create();
        $manager = User::factory()->chapterManager($chapter)->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($manager)->put(route('admin.users.update', $manager), ['role' => User::ROLE_ADMIN, 'reason' => 'Promoting myself'])
            ->assertForbidden();
        $this->assertSame(User::ROLE_MANAGER, $manager->fresh()->role);

        $this->actingAs($admin)->put(route('admin.users.update', $admin), ['role' => User::ROLE_ATTENDEE, 'reason' => 'Stepping down'])
            ->assertSessionHas('error');
        $this->assertTrue($admin->fresh()->isAdmin());

        $other = User::factory()->admin()->create();
        $this->actingAs($admin)->patch(route('admin.users.suspend', $other), ['reason' => 'Review'])->assertSessionHas('success');
        $this->actingAs($admin)->patch(route('admin.users.deactivate', $admin), ['reason' => 'Leaving'])->assertSessionHasErrors('reason');
        $this->assertTrue($admin->fresh()->isActive());
    }

    public function test_suspended_accounts_cannot_sign_in_and_are_signed_out(): void
    {
        $admin = User::factory()->admin()->create();
        $attendee = User::factory()->create();
        $attendee->createToken('phone');

        $this->actingAs($admin)->patch(route('admin.users.suspend', $attendee))->assertSessionHasErrors('reason');
        $this->actingAs($admin)->patch(route('admin.users.suspend', $attendee), ['reason' => 'Payment dispute'])->assertSessionHas('success');

        $attendee->refresh();
        $this->assertTrue($attendee->isSuspended());
        $this->assertSame(0, $attendee->tokens()->count());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'user.suspended', 'user_id' => $admin->id]);

        $this->actingAs($attendee)->get(route('profile.edit'))->assertRedirectToRoute('login');
        $this->assertGuest();
        $this->post(route('login'), ['email' => $attendee->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'This account is suspended: Payment dispute Contact an administrator to have it restored.']);
        $this->assertGuest();

        $this->actingAs($admin)->patch(route('admin.users.reactivate', $attendee))->assertSessionHas('success');
        $this->assertTrue($attendee->fresh()->isActive());
    }

    public function test_an_account_that_was_never_set_up_cannot_sign_in(): void
    {
        $pending = User::factory()->pendingVerification()->create();

        $this->post(route('login'), ['email' => $pending->email, 'password' => 'password'])->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertSame(User::STATUS_PENDING, $pending->accountStatus());
    }

    public function test_deactivation_keeps_every_record_and_accounts_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $attendee = User::factory()->create();
        $registration = Registration::factory()->for($attendee)->for(Event::factory())->checkedIn()->create();

        $this->actingAs($admin)->patch(route('admin.users.deactivate', $attendee), ['reason' => 'Left the association'])->assertSessionHas('success');

        $this->assertModelExists($registration);
        $this->actingAs($admin)->get(route('admin.users.show', $attendee))
            ->assertOk()
            ->assertSee('Left the association')
            ->assertSee('Deactivated account');

        $this->expectException(LogicException::class);
        $attendee->delete();
    }

    public function test_the_list_shows_real_totals_and_a_responsive_table(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->count(2)->create();
        User::factory()->suspended()->create();
        User::factory()->deactivated()->create();

        $this->actingAs($admin)->get(route('admin.users.index'))
            ->assertOk()
            ->assertSeeInOrder(['Total users', '5', 'Active users', '3', 'Pending invitations', '0', 'Suspended accounts', '1'])
            ->assertSee('class="table-wrap"', false)
            ->assertSeeInOrder(['<th>User</th>', '<th>Role</th>', '<th>Chapter</th>', '<th>Account status</th>', '<th>Created</th>'], false)
            ->assertSee('data-label="Account status"', false)
            ->assertSee('#'.$admin->id);
    }

    public function test_the_list_searches_by_name_email_or_id_and_filters_and_pages(): void
    {
        $admin = User::factory()->admin()->create();
        $chapter = Chapter::factory()->create();
        User::factory()->gateStaff($chapter)->create(['first_name' => 'Gina', 'last_name' => 'Gate', 'email' => 'gina@example.com']);
        $speaker = User::factory()->speaker()->create(['first_name' => 'Sol', 'last_name' => 'Speaker', 'email' => 'sol@example.com']);
        User::factory()->suspended()->create(['first_name' => 'Pat', 'last_name' => 'Paused']);

        $this->actingAs($admin)->get(route('admin.users.index', ['q' => 'GINA@example']))->assertSee('Gina Gate')->assertDontSee('Sol Speaker');
        $this->actingAs($admin)->get(route('admin.users.index', ['q' => '#'.$speaker->id]))->assertSee('Sol Speaker')->assertDontSee('Gina Gate');
        $this->actingAs($admin)->get(route('admin.users.index', ['role' => User::ROLE_SPEAKER]))->assertSee('Sol Speaker')->assertDontSee('Gina Gate');
        $this->actingAs($admin)->get(route('admin.users.index', ['chapter' => $chapter->id]))->assertSee('Gina Gate')->assertDontSee('Sol Speaker');
        $this->actingAs($admin)->get(route('admin.users.index', ['status' => User::STATUS_SUSPENDED]))->assertSee('Pat Paused')->assertDontSee('Gina Gate');
        $this->actingAs($admin)->get(route('admin.users.index', ['q' => '%']))->assertSee('No accounts match');

        User::factory()->count(30)->create();
        $this->actingAs($admin)->get(route('admin.users.index', ['page' => 2]))->assertOk()->assertSee('page=1', false);
    }
}
