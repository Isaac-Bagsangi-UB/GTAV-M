<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class UserAccountManagementTest extends TestCase
{
    use RefreshDatabase;

    private const DEACTIVATED_MESSAGE = 'This account has been deactivated. Contact an administrator if you think this is a mistake.';

    public function test_deactivating_keeps_the_account_and_stops_sign_in(): void
    {
        $admin = User::factory()->admin()->create();
        $attendee = User::factory()->create();
        $attendee->createToken('phone');

        $this->actingAs($admin)->patch(route('admin.users.deactivate', $attendee))
            ->assertSessionHas('success');

        $attendee->refresh();
        $this->assertNotNull($attendee->deactivated_at);
        $this->assertSame(0, $attendee->tokens()->count());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'user.deactivated', 'user_id' => $admin->id]);

        auth()->logout();
        $this->post(route('login'), ['email' => $attendee->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => self::DEACTIVATED_MESSAGE]);
        $this->assertGuest();
    }

    public function test_a_deactivated_account_is_signed_out_on_its_next_request(): void
    {
        $attendee = User::factory()->deactivated()->create();

        $this->actingAs($attendee)->get(route('profile.edit'))
            ->assertRedirectToRoute('login')
            ->assertSessionHasErrors(['email' => self::DEACTIVATED_MESSAGE]);
        $this->assertGuest();
    }

    public function test_a_deactivated_account_cannot_get_or_use_an_api_token(): void
    {
        $attendee = User::factory()->deactivated()->create();

        $this->postJson('/api/v1/auth/token', ['email' => $attendee->email, 'password' => 'password'])
            ->assertForbidden()
            ->assertJson(['message' => 'This account has been deactivated.']);

        $token = $attendee->createToken('old')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/me')->assertForbidden();
    }

    public function test_reactivating_restores_sign_in(): void
    {
        $admin = User::factory()->admin()->create();
        $attendee = User::factory()->deactivated()->create();

        $this->actingAs($admin)->patch(route('admin.users.reactivate', $attendee))->assertSessionHas('success');
        $this->assertNull($attendee->fresh()->deactivated_at);

        auth()->logout();
        $this->post(route('login'), ['email' => $attendee->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($attendee->fresh());
    }

    public function test_administrators_cannot_deactivate_themselves(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->patch(route('admin.users.deactivate', $admin))
            ->assertSessionHas('error', 'You cannot deactivate your own account.');

        $this->assertTrue($admin->fresh()->isActive());
    }

    public function test_only_administrators_can_change_account_status(): void
    {
        $chapter = Chapter::factory()->create();
        $manager = User::factory()->chapterManager($chapter)->create();
        $attendee = User::factory()->create();

        $this->actingAs($manager)->patch(route('admin.users.deactivate', $attendee))->assertForbidden();

        $this->assertTrue($attendee->fresh()->isActive());
    }

    public function test_accounts_can_no_longer_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $attendee = User::factory()->create();

        $this->actingAs($admin)->delete('/admin/users/'.$attendee->id)->assertMethodNotAllowed();

        $this->assertModelExists($attendee);
    }

    public function test_editing_changes_access_but_not_the_account_holders_details(): void
    {
        $admin = User::factory()->admin()->create();
        $chapter = Chapter::factory()->create();
        $user = User::factory()->create(['first_name' => 'Aidan', 'email' => 'aidan@example.com', 'phone' => '555-0100']);

        $this->actingAs($admin)->put(route('admin.users.update', $user), [
            'first_name' => 'Changed',
            'email' => 'taken-over@example.com',
            'phone' => '000',
            'password' => 'NewPass12345',
            'role' => User::ROLE_GATE,
            'chapter_id' => $chapter->id,
        ])->assertRedirectToRoute('admin.users.index');

        $user->refresh();
        $this->assertSame(User::ROLE_GATE, $user->role);
        $this->assertSame($chapter->id, $user->chapter_id);
        $this->assertSame('Aidan', $user->first_name);
        $this->assertSame('aidan@example.com', $user->email);
        $this->assertSame('555-0100', $user->phone);
        $this->assertTrue(Hash::check('password', $user->password));
    }

    public function test_the_edit_page_shows_personal_details_read_only(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create(['first_name' => 'Aidan', 'email' => 'aidan@example.com']);

        $this->actingAs($admin)->get(route('admin.users.edit', $user))
            ->assertOk()
            ->assertSee('aidan@example.com')
            ->assertSee('Only Aidan can change these, from their profile.')
            ->assertDontSee('name="email"', false)
            ->assertDontSee('name="password"', false)
            ->assertSee('name="role"', false)
            ->assertSee('Send reset link');
    }

    public function test_new_accounts_set_their_own_password_from_an_emailed_link(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'first_name' => 'Elena',
            'last_name' => 'Marquez',
            'email' => 'elena@example.com',
            'role' => User::ROLE_SPEAKER,
            'password' => 'ChosenByAdmin123',
        ])->assertRedirectToRoute('admin.users.index');

        $user = User::where('email', 'elena@example.com')->sole();
        $this->assertFalse(Hash::check('ChosenByAdmin123', $user->password));
        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_administrators_send_a_reset_link_instead_of_setting_a_password(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $active = User::factory()->create();
        $deactivated = User::factory()->deactivated()->create();

        $this->actingAs($admin)->post(route('admin.users.password-reset', $active))->assertSessionHas('success');
        $this->actingAs($admin)->post(route('admin.users.password-reset', $deactivated))
            ->assertSessionHas('error', 'Reactivate the account before sending a password reset link.');

        Notification::assertSentTo($active, ResetPassword::class);
        Notification::assertNotSentTo($deactivated, ResetPassword::class);
    }

    public function test_the_list_filters_by_status(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create(['first_name' => 'Still', 'last_name' => 'Here']);
        User::factory()->deactivated()->create(['first_name' => 'Long', 'last_name' => 'Gone']);

        $this->actingAs($admin)->get(route('admin.users.index', ['status' => 'deactivated']))
            ->assertOk()
            ->assertSee('Long Gone')
            ->assertSee('Reactivate')
            ->assertDontSee('Still Here');
    }

    public function test_deactivated_speakers_are_not_offered_for_new_sessions(): void
    {
        $event = Event::factory()->create();
        $manager = User::factory()->chapterManager($event->chapter)->create();
        User::factory()->speaker()->create(['first_name' => 'Active', 'last_name' => 'Speaker']);
        User::factory()->speaker()->deactivated()->create(['first_name' => 'Retired', 'last_name' => 'Speaker']);

        $this->actingAs($manager)->get(route('manage.events.show', $event))
            ->assertOk()
            ->assertSee('Active Speaker')
            ->assertDontSee('Retired Speaker');
    }
}
