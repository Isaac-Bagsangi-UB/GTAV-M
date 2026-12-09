<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\PasswordResetController;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> microseconds each request was padded to, instead of really waiting */
    private array $paddedFor = [];

    protected function setUp(): void
    {
        parent::setUp();

        $test = $this;
        $this->app->bind(Timebox::class, fn () => new class($test) extends Timebox
        {
            public function __construct(private PasswordResetTest $test) {}

            public function usleep(int $microseconds): void
            {
                $this->test->recordPadding($microseconds);
            }
        });
    }

    public function recordPadding(int $microseconds): void
    {
        $this->paddedFor[] = $microseconds;
    }

    private function requestLink(string $email): TestResponse
    {
        return $this->from(route('password.request'))->post(route('password.email'), ['email' => $email]);
    }

    /** Asks for a link and returns the token from the email that would have been sent. */
    private function tokenFor(User $user): string
    {
        Notification::fake();
        $this->requestLink($user->email);
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });

        return $token;
    }

    /** @return array<string, string> */
    private function newPassword(User $user, string $token, string $password = 'NewPass2026'): array
    {
        return ['token' => $token, 'email' => $user->email, 'password' => $password, 'password_confirmation' => $password];
    }

    public function test_an_empty_or_badly_formed_email_is_refused_without_sending_anything(): void
    {
        Notification::fake();

        $this->requestLink('')->assertRedirectToRoute('password.request')
            ->assertSessionHasErrors(['email' => 'Enter the email address of your account.']);
        $this->requestLink('not-an-email')
            ->assertSessionHasErrors(['email' => 'Enter a valid email address, like name@example.com.']);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_registered_and_unregistered_addresses_get_the_same_answer_but_only_an_account_gets_an_email(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $registered = $this->requestLink($user->email);
        $unregistered = $this->requestLink('nobody@example.com');

        foreach ([$registered, $unregistered] as $response) {
            $response->assertRedirectToRoute('password.request')->assertSessionHas('reset_link_requested', true)->assertSessionHasNoErrors();
        }
        Notification::assertSentTo($user, ResetPassword::class);
        Notification::assertCount(1);
        $this->assertDatabaseCount('password_reset_tokens', 1);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        // Both answers are padded to the same minimum time, so a slow mail server does not give accounts away.
        $this->assertCount(2, $this->paddedFor);
    }

    public function test_the_check_your_email_notice_appears_only_after_the_request_was_handled(): void
    {
        $this->get(route('password.request'))->assertOk()->assertSee('Send reset link')->assertDontSee('Check your email');

        $this->withSession(['reset_link_requested' => true])->get(route('password.request'))->assertOk()->assertSeeInOrder([
            'Check your email',
            PasswordResetController::SENT_MESSAGE,
            'Your reset link expires after 60 minutes and can only be used once.',
        ])->assertDontSee('Send reset link');
    }

    public function test_a_mail_server_failure_is_reported_logged_without_the_token_and_leaves_no_usable_link(): void
    {
        $user = User::factory()->create();
        Notification::shouldReceive('send')->once()->andThrow(new TransportException('Connection could not be established with host "smtp".'));
        Log::spy();

        $this->requestLink($user->email)->assertRedirectToRoute('password.request')
            ->assertSessionHasErrors(['delivery' => PasswordResetController::DELIVERY_FAILED_MESSAGE])
            ->assertSessionMissing('reset_link_requested');

        $this->assertDatabaseCount('password_reset_tokens', 0);
        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use ($user): bool {
            return $message === 'Password reset email could not be sent.'
                && $context['user_id'] === $user->id
                && $context['error'] === TransportException::class
                && ! array_key_exists('token', $context);
        });
    }

    public function test_repeated_requests_send_one_email_a_minute_and_are_then_rate_limited(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->requestLink($user->email)->assertSessionHas('reset_link_requested');
        // A second request within the minute gets the same answer, but no second email.
        $this->requestLink($user->email)->assertSessionHas('reset_link_requested');
        Notification::assertSentToTimes($user, ResetPassword::class, 1);

        $this->requestLink($user->email)->assertSessionHas('reset_link_requested');
        $this->requestLink($user->email)->assertRedirectToRoute('password.request')
            ->assertSessionHasErrors(['email' => 'Too many reset requests. Please wait a few minutes before trying again.']);

        // The same limits apply to an address with no account, so being limited reveals nothing.
        foreach (range(1, 3) as $attempt) {
            $this->requestLink('nobody@example.com')->assertSessionHas('reset_link_requested');
        }
        $this->requestLink('nobody@example.com')->assertSessionHasErrors('email');
    }

    public function test_one_inbox_cannot_be_flooded_from_many_networks(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        foreach (range(1, 6) as $network) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$network}"])->requestLink($user->email)->assertSessionHasNoErrors();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->requestLink($user->email)->assertSessionHasErrors('email');
    }

    public function test_a_valid_link_changes_the_password_once(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))->assertOk()
            ->assertSee('Choose a new password')->assertDontSee('This reset link no longer works');

        $this->post(route('password.update'), $this->newPassword($user, $token))
            ->assertRedirectToRoute('login')->assertSessionHas('success', 'Your password has been changed. Log in with your new password.');
        $this->assertTrue(Hash::check('NewPass2026', $user->fresh()->password));
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_a_used_link_no_longer_works(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);
        $this->post(route('password.update'), $this->newPassword($user, $token));

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))->assertOk()
            ->assertSee('This reset link no longer works')->assertDontSee('Save new password');
        $this->post(route('password.update'), $this->newPassword($user, $token, 'Another2026'))
            ->assertSessionHasErrors(['token' => PasswordResetController::INVALID_LINK_MESSAGE]);
        $this->assertTrue(Hash::check('NewPass2026', $user->fresh()->password));
    }

    public function test_an_expired_link_no_longer_works(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $this->travel(61)->minutes();

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))->assertSee('This reset link no longer works');
        $this->post(route('password.update'), $this->newPassword($user, $token))->assertSessionHasErrors('token');
        $this->assertFalse(Hash::check('NewPass2026', $user->fresh()->password));
    }

    public function test_a_wrong_token_and_an_unknown_address_look_the_same(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $wrongToken = $this->get(route('password.reset', ['token' => 'not-the-token', 'email' => $user->email]))->assertOk();
        $unknownAddress = $this->get(route('password.reset', ['token' => 'not-the-token', 'email' => 'nobody@example.com']))->assertOk();
        foreach ([$wrongToken, $unknownAddress] as $response) {
            $response->assertSee('This reset link no longer works')->assertDontSee('Save new password');
        }

        $this->post(route('password.update'), $this->newPassword($user, 'not-the-token'))
            ->assertSessionHasErrors(['token' => PasswordResetController::INVALID_LINK_MESSAGE]);
        $this->post(route('password.update'), ['email' => 'nobody@example.com'] + $this->newPassword($user, 'not-the-token'))
            ->assertSessionHasErrors(['token' => PasswordResetController::INVALID_LINK_MESSAGE]);
        // The real link is still usable.
        $this->assertTrue(Password::broker()->tokenExists($user, $token));
    }

    public function test_the_new_password_follows_the_password_policy(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenFor($user);

        $this->post(route('password.update'), $this->newPassword($user, $token, 'onlyletters'))->assertSessionHasErrors('password');
        $this->post(route('password.update'), ['password_confirmation' => 'Different2026'] + $this->newPassword($user, $token))->assertSessionHasErrors('password');

        // A refused password does not use up the link.
        $this->assertTrue(Password::broker()->tokenExists($user, $token));
    }

    public function test_new_passwords_need_letters_and_numbers(): void
    {
        $this->post(route('register'), [
            'role' => 'attendee',
            'first_name' => 'Test',
            'last_name' => 'Person',
            'email' => 'test.person@example.com',
            'company' => 'Test Ltd',
            'password' => 'onlyletters',
            'password_confirmation' => 'onlyletters',
        ])->assertSessionHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'test.person@example.com']);
    }
}
