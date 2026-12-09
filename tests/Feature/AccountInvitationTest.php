<?php

namespace Tests\Feature;

use App\Models\AccountInvitation;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\User;
use App\Notifications\AccountInvitation as InvitationEmail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AccountInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Chapter $chapter;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->admin()->create(['first_name' => 'Amara', 'last_name' => 'Okafor']);
        $this->chapter = Chapter::factory()->create(['name' => 'South East Asia']);
    }

    /** @param  array<string, mixed>  $overrides */
    private function sendInvitation(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.invitations.store'), $overrides + [
            'first_name' => 'Lito', 'last_name' => 'Ramos', 'email' => 'gate.new@example.com',
            'role' => User::ROLE_GATE, 'chapter_id' => $this->chapter->id,
        ]);
    }

    /** The token from the most recent invitation email to this address. */
    private function lastToken(string $email = 'gate.new@example.com'): string
    {
        $token = null;
        Notification::assertSentOnDemand(InvitationEmail::class, function (InvitationEmail $mail, array $channels, object $notifiable) use ($email, &$token): bool {
            if ($notifiable->routes['mail'] === $email) {
                $token = $mail->token;
            }

            return true;
        });

        return $token;
    }

    private function accept(string $token, string $password = 'NewGatePass123'): TestResponse
    {
        return $this->post(route('invitation.accept'), ['token' => $token, 'password' => $password, 'password_confirmation' => $password]);
    }

    public function test_sending_an_invitation_creates_no_account(): void
    {
        $this->sendInvitation()->assertSessionHas('success');

        $invitation = AccountInvitation::sole();
        $this->assertFalse(User::where('email', 'gate.new@example.com')->exists());
        $this->assertSame(AccountInvitation::PENDING, $invitation->currentStatus());
        $this->assertSame($this->chapter->id, $invitation->chapter_id);
        $this->assertSame($this->admin->id, $invitation->invited_by);
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'invitation.created', 'user_id' => $this->admin->id]);

        $token = $this->lastToken();
        $mail = (new InvitationEmail($invitation, $token))->toMail($invitation);
        $this->assertStringEndsWith('/invitation/'.$token, $mail->actionUrl);
        $this->assertStringContainsString('expires in 72 hours', implode(' ', $mail->outroLines));

        // The token is stored only as a hash and appears on no admin page.
        $this->assertNotSame($token, $invitation->token_hash);
        $this->actingAs($this->admin)->get(route('admin.invitations.show', $invitation))->assertOk()->assertDontSee($token);
        $this->actingAs($this->admin)->get(route('admin.invitations.index'))->assertOk()->assertSee('gate.new@example.com')->assertDontSee($token);
        $this->actingAs($this->admin)->get(route('admin.users.index'))->assertOk()->assertDontSee('gate.new@example.com');
    }

    public function test_accepting_creates_the_account_once_with_the_invited_access(): void
    {
        $this->sendInvitation();
        $token = $this->lastToken();
        auth()->logout();

        $this->get(route('invitation.show', $token))->assertOk()->assertSee('Set up your account')->assertSee('Create my account');
        $this->accept($token, 'short')->assertSessionHasErrors('password');
        $this->assertFalse(User::where('email', 'gate.new@example.com')->exists());

        $this->accept($token)->assertRedirect();
        $user = User::where('email', 'gate.new@example.com')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(User::ROLE_GATE, $user->role);
        $this->assertSame($this->chapter->id, $user->chapter_id);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->isActive());
        $this->assertTrue(Hash::check('NewGatePass123', $user->password));
        $this->assertSame(AccountInvitation::ACCEPTED, AccountInvitation::sole()->currentStatus());
        $this->assertSame($user->id, AccountInvitation::sole()->user_id);

        auth()->logout();
        $this->get(route('invitation.show', $token))->assertSee('This invitation link no longer works');
        $this->accept($token, 'Another12345')->assertSessionHasErrors('token');
        $this->assertSame(1, User::where('email', 'gate.new@example.com')->count());
        $this->accept('made-up-token')->assertSessionHasErrors('token');
    }

    public function test_a_second_invitation_to_a_pending_address_is_refused_in_any_letter_case(): void
    {
        $this->sendInvitation();

        $this->sendInvitation(['email' => '  Gate.NEW@Example.com '])->assertSessionHasErrors('email');

        $this->assertSame(1, AccountInvitation::count());
        Notification::assertSentOnDemandTimes(InvitationEmail::class, 1);
    }

    public function test_the_database_keeps_one_pending_invitation_per_address(): void
    {
        AccountInvitation::factory()->create(['email' => 'race@example.com', 'pending_email' => 'race@example.com']);

        $this->expectException(UniqueConstraintViolationException::class);
        AccountInvitation::factory()->create(['email' => 'race@example.com', 'pending_email' => 'race@example.com']);
    }

    public function test_an_address_with_an_account_cannot_be_invited(): void
    {
        User::factory()->create(['email' => 'elena@example.com']);

        $this->sendInvitation(['email' => 'ELENA@example.com', 'role' => User::ROLE_ATTENDEE, 'chapter_id' => null])
            ->assertSessionHasErrors(['email' => 'An account with elena@example.com already exists. Change its role or chapter from the account instead of inviting it again.']);

        $this->assertSame(0, AccountInvitation::count());
        Notification::assertNothingSent();
    }

    public function test_an_invitation_cannot_be_accepted_once_the_address_has_an_account(): void
    {
        $this->sendInvitation();
        $token = $this->lastToken();
        auth()->logout();
        User::factory()->create(['email' => 'gate.new@example.com']);

        $this->accept($token)->assertSessionHasErrors('token');

        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'gate.new@example.com')->count());
    }

    public function test_an_expired_link_stops_working_and_a_resend_replaces_it(): void
    {
        $this->sendInvitation();
        $oldToken = $this->lastToken();
        $invitation = AccountInvitation::sole();
        $this->travel(73)->hours();

        $this->assertSame(AccountInvitation::EXPIRED, $invitation->fresh()->currentStatus());
        $this->get(route('invitation.show', $oldToken))->assertSee('This invitation link no longer works');
        $this->actingAs($this->admin)->get(route('admin.invitations.index', ['status' => AccountInvitation::EXPIRED]))->assertSee('gate.new@example.com');

        $this->actingAs($this->admin)->post(route('admin.invitations.resend', $invitation))->assertSessionHas('success');
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'invitation.resent']);
        $newToken = $this->lastToken();
        $this->assertNotSame($oldToken, $newToken);
        auth()->logout();

        $this->accept($oldToken)->assertSessionHasErrors('token');
        $this->accept($newToken)->assertRedirect();
        $this->assertSame(2, $invitation->fresh()->sent_count);
    }

    public function test_a_lapsed_invitation_frees_the_address_for_a_new_one(): void
    {
        $lapsed = AccountInvitation::factory()->lapsed()->create(['email' => 'gate.new@example.com', 'pending_email' => 'gate.new@example.com']);

        $this->sendInvitation()->assertSessionHas('success');

        $this->assertSame(AccountInvitation::EXPIRED, $lapsed->fresh()->status);
        $this->assertSame(2, AccountInvitation::where('email', 'gate.new@example.com')->count());
    }

    public function test_resending_is_throttled_and_closed_invitations_cannot_be_resent(): void
    {
        $this->sendInvitation();
        $invitation = AccountInvitation::sole();

        $this->actingAs($this->admin)->post(route('admin.invitations.resend', $invitation))->assertSessionHas('error');
        Notification::assertSentOnDemandTimes(InvitationEmail::class, 1);

        $cancelled = AccountInvitation::factory()->cancelled()->create();
        $this->actingAs($this->admin)->post(route('admin.invitations.resend', $cancelled))->assertSessionHasErrors('invitation');
        Notification::assertSentOnDemandTimes(InvitationEmail::class, 1);
    }

    public function test_cancelling_or_expiring_stops_the_link_and_keeps_the_record(): void
    {
        $this->sendInvitation();
        $cancelToken = $this->lastToken();
        $cancelled = AccountInvitation::sole();
        $this->sendInvitation(['email' => 'second@example.com']);
        $expireToken = $this->lastToken('second@example.com');
        $expired = AccountInvitation::where('email', 'second@example.com')->sole();

        $this->actingAs($this->admin)->post(route('admin.invitations.cancel', $cancelled), ['reason' => 'Wrong chapter'])->assertSessionHas('success');
        $this->actingAs($this->admin)->post(route('admin.invitations.expire', $expired))->assertSessionHas('success');

        $this->assertSame(AccountInvitation::CANCELLED, $cancelled->fresh()->currentStatus());
        $this->assertSame('Wrong chapter', $cancelled->fresh()->closed_reason);
        $this->assertSame(AccountInvitation::EXPIRED, $expired->fresh()->currentStatus());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'invitation.cancelled', 'user_id' => $this->admin->id]);
        $this->actingAs($this->admin)->get(route('admin.invitations.show', $cancelled))->assertOk()->assertSee('Wrong chapter');

        auth()->logout();
        $this->accept($cancelToken)->assertSessionHasErrors('token');
        $this->accept($expireToken)->assertSessionHasErrors('token');
        $this->assertSame(1, User::count());

        $this->actingAs($this->admin)->post(route('admin.invitations.cancel', $cancelled))->assertSessionHasErrors('invitation');
    }

    public function test_only_administrators_manage_invitations(): void
    {
        $manager = User::factory()->chapterManager($this->chapter)->create();
        $invitation = AccountInvitation::factory()->create();

        $this->actingAs($manager)->get(route('admin.invitations.index'))->assertForbidden();
        $this->actingAs($manager)->post(route('admin.invitations.store'), [
            'first_name' => 'Self', 'last_name' => 'Promoted', 'email' => 'boss@example.com', 'role' => User::ROLE_ADMIN,
        ])->assertForbidden();
        $this->actingAs($manager)->post(route('admin.invitations.cancel', $invitation))->assertForbidden();

        $this->assertSame(1, AccountInvitation::count());
    }

    public function test_the_role_and_chapter_must_be_valid_when_sending(): void
    {
        $inactive = Chapter::factory()->inactive()->create();

        $this->sendInvitation(['chapter_id' => null])->assertSessionHasErrors('chapter_id');
        $this->sendInvitation(['chapter_id' => $inactive->id])->assertSessionHasErrors('chapter_id');
        $this->sendInvitation(['chapter_id' => 999999])->assertSessionHasErrors('chapter_id');
        $this->sendInvitation(['role' => 'superuser'])->assertSessionHasErrors('role');
        $this->assertSame(0, AccountInvitation::count());

        // Roles without a chapter ignore whatever chapter is sent, even an inactive one, and never keep it.
        $this->sendInvitation(['role' => User::ROLE_ADMIN, 'chapter_id' => $inactive->id])->assertSessionHas('success');
        $this->assertNull(AccountInvitation::sole()->chapter_id);
    }

    public function test_the_form_asks_for_a_role_and_shows_the_chapter_only_for_chapter_roles(): void
    {
        $this->actingAs($this->admin)->get(route('admin.invitations.create'))
            ->assertOk()
            ->assertSee('<option value="" disabled selected>Select a role</option>', false)
            ->assertSee('data-chapter-roles="'.implode(',', User::CHAPTER_ROLES).'"', false)
            ->assertSee('data-chapter-field', false)
            ->assertSee('Select a chapter');
    }

    public function test_an_invitation_cannot_be_accepted_after_its_chapter_closes(): void
    {
        $this->sendInvitation();
        $token = $this->lastToken();
        auth()->logout();
        $this->chapter->forceFill(['status' => Chapter::INACTIVE])->save();

        $this->accept($token)->assertSessionHasErrors('token');

        $this->assertFalse(User::where('email', 'gate.new@example.com')->exists());
    }

    public function test_opening_the_link_while_signed_in_offers_to_log_out_and_continue(): void
    {
        $this->sendInvitation();
        $token = $this->lastToken();
        $link = route('invitation.show', $token);

        $this->actingAs($this->admin)->get($link)
            ->assertOk()
            ->assertSee('this browser is signed in as', false)
            ->assertSee('Log out and continue')
            ->assertDontSee('Create my account');
        $this->accept($token)->assertSessionHasErrors('token');

        $this->actingAs($this->admin)->post(route('invitation.sign-out', $token))->assertRedirect($link);
        $this->assertGuest();
        $this->get($link)->assertSee('Create my account');
    }

    public function test_an_old_style_pending_account_is_activated_by_accepting(): void
    {
        $legacy = User::factory()->pendingVerification()->create(['email' => 'legacy@example.com']);
        AccountInvitation::factory()->withToken('legacy-token')->create(['email' => 'legacy@example.com', 'pending_email' => 'legacy@example.com', 'user_id' => $legacy->id]);

        $this->accept('legacy-token')->assertRedirect();

        $this->assertAuthenticatedAs($legacy->fresh());
        $this->assertTrue($legacy->fresh()->isActive());
        $this->assertSame(1, User::where('email', 'legacy@example.com')->count());
    }

    public function test_the_invitation_is_kept_when_the_email_cannot_be_sent(): void
    {
        // Real sending this time, to a mail server that refuses the connection.
        Notification::swap(new ChannelManager($this->app));
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 9, 'mail.mailers.smtp.timeout' => 2]);

        $this->sendInvitation(['email' => 'mia@example.com', 'role' => User::ROLE_ATTENDEE, 'chapter_id' => null])->assertSessionHas('error');

        $invitation = AccountInvitation::sole();
        $this->assertTrue($invitation->awaitingDelivery());
        $this->assertNull($invitation->token_hash);
        $this->assertFalse(User::where('email', 'mia@example.com')->exists());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'invitation.delivery_failed']);
        $this->actingAs($this->admin)->get(route('admin.invitations.show', $invitation))->assertSee('Resend');
    }
}
