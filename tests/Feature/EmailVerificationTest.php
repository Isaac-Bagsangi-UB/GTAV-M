<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\EmailVerificationController;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * One account of every role, with its own dashboard route.
     *
     * @return array<string, array{string, string}>
     */
    public static function roles(): array
    {
        return [
            'Global Event Administrator' => [User::ROLE_ADMIN, 'manage.dashboard'],
            'Regional Chapter Manager' => [User::ROLE_MANAGER, 'manage.dashboard'],
            'Corporate Attendee' => [User::ROLE_ATTENDEE, 'attendee.dashboard'],
            'Guest Speaker' => [User::ROLE_SPEAKER, 'speaker.dashboard'],
            'Venue Gate Staff' => [User::ROLE_GATE, 'gate.scanner'],
        ];
    }

    private function account(string $role, bool $verified = true): User
    {
        $factory = User::factory()->state(['role' => $role]);
        if (in_array($role, User::CHAPTER_ROLES, true)) {
            $factory = $factory->state(['chapter_id' => Chapter::factory()->create()->id]);
        }

        return ($verified ? $factory : $factory->unverified())->create();
    }

    private function link(User $user, int $minutes = 60): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addMinutes($minutes), [
            'id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification()),
        ]);
    }

    #[DataProvider('roles')]
    public function test_an_unconfirmed_account_of_any_role_cannot_open_its_dashboard_by_page_ajax_or_direct_url(string $role, string $home): void
    {
        $user = $this->account($role, verified: false);

        $this->actingAs($user)->get(route($home))->assertRedirectToRoute('verification.notice');
        $this->actingAs($user)->getJson(route($home))->assertForbidden()->assertJson(['message' => 'Your email address is not verified.']);
        $this->actingAs($user)->get(route('notifications.index'))->assertRedirectToRoute('verification.notice');
        // Confirming does not wait in front of somebody else's area: those stay closed whatever the email status.
        $this->actingAs($user)->get(route('admin.users.index'))->assertRedirectToRoute('verification.notice');
    }

    #[DataProvider('roles')]
    public function test_a_confirmed_account_reaches_its_own_dashboard_and_still_only_that(string $role, string $home): void
    {
        $user = $this->account($role);

        $this->actingAs($user)->get(route('verification.notice'))->assertRedirectToRoute($home);
        $this->actingAs($user)->get(route($home))->assertOk();

        foreach (array_unique(array_column(self::roles(), 1)) as $otherHome) {
            if ($otherHome !== $home) {
                $this->actingAs($user)->get(route($otherHome))->assertForbidden();
            }
        }
        if ($role !== User::ROLE_ADMIN) {
            $this->actingAs($user)->get(route('admin.users.index'))->assertForbidden();
        }
    }

    public function test_signing_up_emails_a_link_and_opens_the_confirmation_page_with_a_masked_address(): void
    {
        Notification::fake();

        $this->post('/register', [
            'role' => User::ROLE_ATTENDEE, 'first_name' => 'Maria', 'last_name' => 'Santos', 'email' => 'maria.santos@example.com',
            'company' => 'Harbor Freight Co', 'password' => 'secret123', 'password_confirmation' => 'secret123', 'terms' => '1',
        ])->assertRedirectToRoute('verification.notice');

        $user = User::sole();
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);

        $this->get(route('verification.notice'))->assertOk()
            ->assertSee('to <strong>ma••••••••••@example.com</strong>', false)
            ->assertSee('Send a new link')
            ->assertSee('60 minutes')
            ->assertSee('Log out');
    }

    public function test_the_emailed_link_confirms_the_address_once_and_sends_the_person_to_their_dashboard(): void
    {
        $user = $this->account(User::ROLE_SPEAKER, verified: false);
        $link = $this->link($user);

        $this->actingAs($user)->get($link)->assertRedirectToRoute('speaker.dashboard')
            ->assertSessionHas('success', EmailVerificationController::CONFIRMED_MESSAGE);

        $confirmedAt = $user->fresh()->email_verified_at;
        $this->assertNotNull($confirmedAt);
        $this->assertSame(User::ROLE_SPEAKER, $user->fresh()->role);
        $this->assertSame(1, AuditLog::where('action', 'user.email_verified')->count());

        // Opening it again changes nothing.
        $this->travel(5)->minutes();
        $this->actingAs($user)->get($link)->assertRedirectToRoute('speaker.dashboard')
            ->assertSessionHas('status', EmailVerificationController::ALREADY_CONFIRMED_MESSAGE);
        $this->assertEquals($confirmedAt, $user->fresh()->email_verified_at);
        $this->assertSame(1, AuditLog::where('action', 'user.email_verified')->count());
    }

    public function test_expired_tampered_and_outdated_links_are_refused_with_a_clear_message(): void
    {
        $user = $this->account(User::ROLE_ATTENDEE, verified: false);

        $expired = $this->link($user, minutes: 60);
        $this->travel(61)->minutes();
        $this->actingAs($user)->get($expired)->assertRedirectToRoute('verification.notice')
            ->assertSessionHas('error', EmailVerificationController::EXPIRED_MESSAGE);

        $this->actingAs($user)->get($this->link($user).'x')->assertRedirectToRoute('verification.notice')
            ->assertSessionHas('error', EmailVerificationController::INVALID_MESSAGE);

        // A link for the address the account had before an email change.
        $oldAddressLink = $this->link($user);
        $user->forceFill(['email' => 'renamed@example.com'])->save();
        $this->actingAs($user)->get($oldAddressLink)->assertRedirectToRoute('verification.notice')
            ->assertSessionHas('error', EmailVerificationController::INVALID_MESSAGE);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_a_link_only_confirms_the_account_it_was_sent_to(): void
    {
        $owner = $this->account(User::ROLE_ATTENDEE, verified: false);
        $someoneElse = $this->account(User::ROLE_ATTENDEE, verified: false);

        $this->actingAs($someoneElse)->get($this->link($owner))->assertRedirectToRoute('verification.notice')
            ->assertSessionHas('error', EmailVerificationController::OTHER_ACCOUNT_MESSAGE);

        $this->assertFalse($owner->fresh()->hasVerifiedEmail());
        $this->assertFalse($someoneElse->fresh()->hasVerifiedEmail());
        // Opening a link while signed out asks for the sign-in first.
        auth()->logout();
        $this->get($this->link($owner))->assertRedirectToRoute('login');
    }

    public function test_new_links_are_limited_to_one_a_minute_and_six_an_hour(): void
    {
        Notification::fake();
        $user = $this->account(User::ROLE_ATTENDEE, verified: false);

        $this->actingAs($user)->from(route('verification.notice'))->post(route('verification.send'))
            ->assertRedirectToRoute('verification.notice')->assertSessionHas('status', EmailVerificationController::SENT_MESSAGE);
        $this->actingAs($user)->from(route('verification.notice'))->post(route('verification.send'))
            ->assertRedirectToRoute('verification.notice')->assertSessionHas('error');
        Notification::assertSentToTimes($user, VerifyEmail::class, 1);

        for ($minute = 1; $minute <= 6; $minute++) {
            $this->travel(61)->seconds();
            $this->actingAs($user)->post(route('verification.send'));
        }
        Notification::assertSentToTimes($user, VerifyEmail::class, 6);
    }

    public function test_a_failed_delivery_is_reported_instead_of_claimed_as_sent(): void
    {
        $user = $this->account(User::ROLE_ATTENDEE, verified: false);
        Notification::shouldReceive('send')->andThrow(new RuntimeException('Mail server refused the connection.'));

        $this->actingAs($user)->from(route('verification.notice'))->post(route('verification.send'))
            ->assertSessionHas('error', EmailVerificationController::DELIVERY_FAILED_MESSAGE)
            ->assertSessionMissing('status');
    }

    public function test_suspended_deactivated_and_unfinished_accounts_stay_blocked_whatever_their_email_status(): void
    {
        $suspended = User::factory()->suspended()->unverified()->create();
        $deactivated = User::factory()->deactivated()->unverified()->create();
        $pendingInvitation = User::factory()->pendingVerification()->create();

        foreach ([$suspended, $deactivated, $pendingInvitation] as $blocked) {
            $this->actingAs($blocked)->get($this->link($blocked))->assertRedirectToRoute('login');
            $this->assertGuest();
            $this->assertFalse($blocked->fresh()->hasVerifiedEmail());
        }

        $this->assertSame(User::STATUS_PENDING, $pendingInvitation->fresh()->accountStatus());
        $this->actingAs(User::factory()->suspended()->create())->get(route('attendee.dashboard'))->assertRedirectToRoute('login');
    }

    public function test_the_api_applies_the_same_rule_and_tells_the_app_what_is_missing(): void
    {
        $attendee = $this->account(User::ROLE_ATTENDEE, verified: false);
        Sanctum::actingAs($attendee);

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.email_verified', false);
        $this->getJson('/api/v1/registrations')->assertForbidden()->assertJson(['message' => 'Your email address is not verified.']);

        Sanctum::actingAs($this->account(User::ROLE_GATE, verified: false));
        $this->postJson('/api/v1/checkins/scan', ['code' => 'anything'])->assertForbidden();

        Sanctum::actingAs($this->account(User::ROLE_MANAGER, verified: false));
        $this->getJson('/api/v1/reports/chapters')->assertForbidden();

        $attendee->markEmailAsVerified();
        Sanctum::actingAs($attendee->fresh());
        $this->getJson('/api/v1/registrations')->assertOk();
    }

    public function test_changing_the_sign_in_email_needs_the_new_address_confirmed_without_locking_the_account(): void
    {
        Notification::fake();
        $manager = User::factory()->chapterManager(Chapter::factory()->create())
            ->create(['email' => 'old@example.com', 'invited_at' => now()->subMonth()]);

        $this->actingAs($manager)->put(route('profile.update'), [
            'first_name' => $manager->first_name, 'last_name' => $manager->last_name,
            'email' => 'new@example.com', 'current_password' => 'password',
        ])->assertRedirectToRoute('verification.notice');

        $manager->refresh();
        $this->assertSame('new@example.com', $manager->email);
        $this->assertFalse($manager->hasVerifiedEmail());
        $this->assertSame(User::STATUS_ACTIVE, $manager->accountStatus());
        Notification::assertSentTo($manager, VerifyEmail::class);
        $this->assertSame(1, AuditLog::where('action', 'profile.email_changed')->count());

        $this->actingAs($manager)->get(route('manage.dashboard'))->assertRedirectToRoute('verification.notice');
        $this->actingAs($manager)->get($this->link($manager))->assertRedirectToRoute('manage.dashboard');
        $this->assertSame(User::ROLE_MANAGER, $manager->fresh()->role);
    }
}
