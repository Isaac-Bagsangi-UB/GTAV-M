<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\Material;
use App\Models\Registration;
use App\Models\User;
use App\Support\SignOut;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Logging out, an expired session, another person signing in on the same browser, a changed role: none of them may
 * leave a private page reachable through Back, Forward, Refresh, a bookmark or a background request.
 */
class SessionSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, User> one account per role */
    private function everyRole(): array
    {
        $event = Event::factory()->create();

        return [
            'administrator' => User::factory()->admin()->create(),
            'chapter manager' => User::factory()->chapterManager($event->chapter)->create(),
            'attendee' => User::factory()->create(),
            'speaker' => User::factory()->speaker()->create(),
            'gate staff' => User::factory()->gateStaffAt($event)->create(),
        ];
    }

    private function assertNotStored(TestResponse $response, string $case = ''): void
    {
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl, $case);
        $this->assertStringContainsString('private', $cacheControl, $case);
        $this->assertSame('no-cache', $response->headers->get('Pragma'), $case);
    }

    public function test_every_role_reaches_its_own_dashboard_and_it_is_never_stored_by_the_browser(): void
    {
        foreach ($this->everyRole() as $role => $user) {
            $response = $this->actingAs($user)->get(route($user->homeRoute()))->assertOk();
            $this->assertNotStored($response, $role);
        }
    }

    public function test_public_pages_keep_normal_caching_but_the_sign_in_forms_do_not(): void
    {
        $this->assertStringNotContainsString('no-store', (string) $this->get(route('home'))->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('no-store', (string) $this->get(route('events.index'))->headers->get('Cache-Control'));
        $this->assertNotStored($this->get(route('login')));
        $this->assertNotStored($this->get(route('password.request')));
    }

    public function test_logout_destroys_the_session_and_every_private_page_then_asks_for_a_login(): void
    {
        $registration = Registration::factory()->create();
        $material = Material::factory()->create(['event_id' => $registration->event_id]);
        $user = $registration->user;

        $this->actingAs($user)->get(route('attendee.dashboard'))->assertOk();
        $sessionId = session()->getId();
        $token = session()->token();

        $this->post(route('logout'))->assertRedirectToRoute('home')->assertSessionHas('status', 'You have logged out.');
        $this->assertGuest();
        $this->assertNotSame($sessionId, session()->getId());
        $this->assertNotSame($token, session()->token());

        // Back, Forward and Refresh all ask the server again (the pages were never stored), and get the login page.
        foreach ([route('attendee.dashboard'), route('registrations.index'), route('profile.edit'), route('materials.download', $material), route('registrations.pass', $registration)] as $url) {
            $this->get($url)->assertRedirectToRoute('login');
        }
        $this->get(route('login'))->assertSee('You have logged out. Log in again to open that page.');
    }

    public function test_an_expired_session_sends_people_to_log_in_again_with_a_clear_message(): void
    {
        $manager = User::factory()->chapterManager(Chapter::factory()->create())->create();

        // The session is gone, but the browser still has the marker from when it was signed in.
        $this->withCookie(SignOut::MARKER, (string) $manager->id)->get(route('manage.dashboard'))
            ->assertRedirectToRoute('login')
            ->assertSessionHas('error', 'Your session has expired. Please log in again.');
        $this->get(route('login'))->assertSee('Your session has expired. Please log in again.')->assertDontSee($manager->email);

        // Someone who was never signed in is just shown the login form.
        $this->flushSession();
        $this->defaultCookies = [];
        $this->get(route('manage.dashboard'))->assertRedirectToRoute('login')->assertSessionMissing('error');
    }

    public function test_background_requests_get_an_authentication_error_instead_of_a_login_page(): void
    {
        $this->getJson(route('notifications.feed'))->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
        $this->get(route('admin.audit-log'), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html'])->assertUnauthorized();
        $this->getJson('/api/v1/events/1/attendees')->assertUnauthorized();
    }

    public function test_a_form_sent_after_its_session_ended_is_explained_rather_than_failing(): void
    {
        Route::middleware('web')->post('/_test/stale-form', fn () => throw new TokenMismatchException);

        $this->post('/_test/stale-form')->assertRedirectToRoute('login')->assertSessionHas('error', 'Your session has expired. Please log in again.');
        $this->actingAs(User::factory()->create())->from(route('profile.edit'))->post('/_test/stale-form', ['first_name' => 'Kept', 'password' => 'secret1'])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('error')
            ->assertSessionHasInput('first_name', 'Kept')
            ->assertSessionMissing('_old_input.password');
        $this->postJson('/_test/stale-form')->assertStatus(419);
    }

    public function test_after_login_a_queued_page_is_only_followed_when_it_is_safe_for_that_person(): void
    {
        $admin = User::factory()->admin()->create();
        $attendee = User::factory()->create();

        // The page someone asked for before logging in, when their role may open it.
        $this->get(route('admin.users.index'))->assertRedirectToRoute('login');
        $this->post(route('login'), ['email' => $admin->email, 'password' => 'password'])->assertRedirect(route('admin.users.index'));
        $this->post(route('logout'));

        // An attendee never lands on an administrator page, whatever was queued.
        $this->get(route('admin.users.index'));
        $this->post(route('login'), ['email' => $attendee->email, 'password' => 'password'])->assertRedirect(route('attendee.dashboard'));
        $this->post(route('logout'));

        // Never off-site.
        $this->withSession(['url.intended' => 'https://evil.example/steal'])
            ->post(route('login'), ['email' => $attendee->email, 'password' => 'password'])->assertRedirect(route('attendee.dashboard'));
    }

    public function test_switching_accounts_on_one_browser_never_reaches_the_previous_persons_pages(): void
    {
        $previous = Registration::factory()->create();
        $next = User::factory()->create();

        // The previous person's session expired on their registrations page; the next person signs in on that browser.
        $this->withCookie(SignOut::MARKER, (string) $previous->user_id)->get(route('registrations.pass', $previous))->assertRedirectToRoute('login');
        $this->post(route('login'), ['email' => $next->email, 'password' => 'password'])->assertRedirect(route('attendee.dashboard'));

        $this->get(route('registrations.pass', $previous))->assertForbidden();
        $this->get(route('registrations.index'))->assertOk()->assertDontSee($previous->event->title);
    }

    public function test_a_role_change_or_deactivation_applies_on_the_very_next_request(): void
    {
        $manager = User::factory()->chapterManager(Chapter::factory()->create())->create();
        $this->actingAs($manager)->get(route('manage.dashboard'))->assertOk();

        $manager->forceFill(['role' => User::ROLE_ATTENDEE, 'chapter_id' => null])->save();
        $this->get(route('manage.dashboard'))->assertForbidden();
        $this->get(route('attendee.dashboard'))->assertOk();

        $manager->forceFill(['deactivated_at' => now()])->save();
        $this->get(route('attendee.dashboard'))->assertRedirectToRoute('login')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_typing_another_roles_address_is_refused_for_every_role(): void
    {
        $roles = $this->everyRole();
        $refused = [
            'chapter manager' => [route('admin.users.index'), route('admin.audit-log')],
            'attendee' => [route('manage.dashboard'), route('admin.users.index'), route('gate.scanner'), route('speaker.dashboard')],
            'speaker' => [route('manage.dashboard'), route('registrations.index'), route('gate.scanner')],
            'gate staff' => [route('manage.dashboard'), route('admin.users.index'), route('speaker.dashboard')],
        ];

        foreach ($refused as $role => $urls) {
            foreach ($urls as $url) {
                $this->actingAs($roles[$role])->get($url)->assertForbidden();
            }
        }
    }

    public function test_a_signed_in_person_is_sent_from_the_guest_only_pages_to_their_own_home(): void
    {
        foreach ($this->everyRole() as $role => $user) {
            $this->actingAs($user);
            foreach (['login', 'register', 'password.request'] as $page) {
                $this->get(route($page))->assertRedirect(route($user->homeRoute()));
            }
            $this->get(route('password.reset', 'any-token'))->assertRedirect(route($user->homeRoute()));
        }
    }

    public function test_the_page_can_ask_which_account_the_browser_is_signed_in_as(): void
    {
        $this->getJson(route('session.status'))->assertOk()->assertExactJson(['authenticated' => false, 'user_id' => null]);
        $this->get(route('home'))->assertSee('name="session-user" content=""', false)->assertSee('Log in');

        $user = User::factory()->create();
        $response = $this->actingAs($user)->getJson(route('session.status'))->assertExactJson(['authenticated' => true, 'user_id' => $user->id]);
        $this->assertNotStored($response);
        $this->get(route('attendee.dashboard'))->assertSee('name="session-user" content="'.$user->id.'"', false);
    }
}
