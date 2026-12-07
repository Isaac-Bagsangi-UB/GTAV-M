<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Tests\TestCase;

class EventBrowseTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_feed_lists_upcoming_published_events_with_price_and_seats(): void
    {
        $event = Event::factory()->capacity(40)->create(['title' => 'Lisbon Trade Expo', 'ticket_price' => 0]);
        Registration::factory()->for($event)->count(3)->create();
        Event::factory()->create(['title' => 'Hidden Draft Expo', 'status' => 'draft']);
        Event::factory()->create(['title' => 'Finished Expo', 'starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(2)]);

        $this->get(route('events.index'))
            ->assertOk()
            ->assertSeeInOrder(['Lisbon Trade Expo', 'Free', '37 of 40 left'])
            ->assertDontSee('Hidden Draft Expo')
            ->assertDontSee('Finished Expo')
            ->assertViewHas('upcomingCount', 1);
    }

    public function test_the_when_filter_keeps_events_inside_the_time_window(): void
    {
        Event::factory()->create(['title' => 'This Week Summit', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHours(8), 'registration_closes_at' => now()->addDays(2)]);
        Event::factory()->create(['title' => 'Far Away Expo', 'starts_at' => now()->addMonths(5), 'ends_at' => now()->addMonths(5)->addHours(8)]);

        $this->get(route('events.index', ['when' => 'week']))
            ->assertOk()
            ->assertSee('This Week Summit')
            ->assertDontSee('Far Away Expo')
            ->assertSee('Next 7 days');
    }

    public function test_the_open_filter_hides_full_and_not_yet_open_events(): void
    {
        Event::factory()->create(['title' => 'Open Expo']);
        $full = Event::factory()->capacity(1)->create(['title' => 'Sold Out Expo']);
        Registration::factory()->for($full)->create();
        Event::factory()->registrationNotOpen()->create(['title' => 'Later Expo']);

        $this->get(route('events.index', ['open' => 1]))
            ->assertOk()
            ->assertSee('Open Expo')
            ->assertDontSee('Sold Out Expo')
            ->assertDontSee('Later Expo')
            ->assertViewHas('openCount', 1);
    }

    public function test_an_unknown_type_or_time_window_is_ignored(): void
    {
        Event::factory()->create(['title' => 'Any Expo']);

        $this->get(route('events.index', ['type' => 'nonsense', 'when' => 'forever']))
            ->assertOk()
            ->assertSee('Any Expo')
            ->assertViewHas('activeType', null)
            ->assertViewHas('activeWindow', null);
    }

    public function test_an_attendee_sees_which_events_they_hold_a_pass_for(): void
    {
        $attendee = User::factory()->create();
        $mine = Event::factory()->create();
        $other = Event::factory()->create();
        Registration::factory()->for($attendee)->for($mine)->create();
        Registration::factory()->for($attendee)->for($other)->cancelled()->create();

        $this->actingAs($attendee)
            ->get(route('events.index'))
            ->assertOk()
            ->assertViewHas('connections', [$mine->id => 'pass'])
            ->assertSee('You have a pass');
    }

    public function test_a_speaker_and_a_chapter_manager_see_their_own_events_marked(): void
    {
        $talk = Event::factory()->create();
        $speaker = User::factory()->speaker()->create();
        $talk->speakers()->attach($speaker->id, ['topic' => 'Customs data']);

        $managed = Event::factory()->create();
        $manager = User::factory()->chapterManager($managed->chapter)->create();

        $this->actingAs($speaker)->get(route('events.index'))
            ->assertViewHas('connections', [$talk->id => 'speaking'])
            ->assertSee('You are speaking');

        $this->actingAs($manager)->get(route('events.index'))
            ->assertViewHas('connections', [$managed->id => 'manage'])
            ->assertSee('Your chapter');
    }

    public function test_an_administrator_gets_no_ribbons_because_they_manage_every_event(): void
    {
        Event::factory()->count(2)->create();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('events.index'))
            ->assertOk()
            ->assertViewHas('connections', [])
            ->assertDontSee('Your chapter');
    }

    public function test_every_role_has_the_browse_events_link_in_the_menu(): void
    {
        $chapter = Event::factory()->create()->chapter;
        $users = [
            'guest' => null,
            'attendee' => User::factory()->create(),
            'speaker' => User::factory()->speaker()->create(),
            'gate staff' => User::factory()->gateStaff($chapter)->create(),
            'chapter manager' => User::factory()->chapterManager($chapter)->create(),
            'administrator' => User::factory()->admin()->create(),
        ];

        foreach ($users as $role => $user) {
            if ($user) {
                $this->actingAs($user);
            }
            $menu = str($this->get(route('events.index'))->assertOk()->getContent())->between('aria-label="Main"', '</nav>');

            $this->assertMatchesRegularExpression(
                '#<a href="'.preg_quote(route('events.index'), '#').'"\s+class="(sidebar-link )?active"(\s+data-tip="Browse events")?\s+aria-current="page"\s*>.*?Browse events(</span>)?\s*</a>#s',
                (string) $menu,
                "The {$role} menu has no current Browse events link."
            );
        }
    }

    public function test_the_spotlight_is_the_biggest_upcoming_main_event(): void
    {
        Event::factory()->capacity(500)->create(['title' => 'Large Hall Expo']);
        $flagship = Event::factory()->capacity(200)->create(['title' => 'Flagship Summit']);
        Event::factory()->count(3)->create(['parent_id' => $flagship->id, 'chapter_id' => $flagship->chapter_id]);
        Event::factory()->capacity(900)->registrationClosed()->create(['title' => 'Closed Giant Expo']);

        $this->assertTrue(Event::spotlight()->is($flagship), 'The event with the most sessions inside it leads.');

        $this->get(route('events.index'))
            ->assertOk()
            ->assertSeeInOrder(['Flagship event', 'Flagship Summit', '3 sessions inside', 'Reserve your seat', 'Showing']);
    }

    public function test_the_spotlight_falls_back_to_the_next_main_event_and_hides_when_filtering(): void
    {
        $next = Event::factory()->registrationClosed()->create(['title' => 'Next Closed Expo']);

        $this->assertTrue(Event::spotlight()->is($next));

        $this->get(route('events.index', ['type' => 'expo']))
            ->assertOk()
            ->assertViewHas('spotlight', null)
            ->assertDontSee('Flagship event');
    }

    public function test_the_log_in_and_sign_up_pages_are_only_the_form(): void
    {
        Event::factory()->create(['title' => 'Showcase Expo']);

        $this->get(route('login'))
            ->assertOk()
            ->assertSeeInOrder(['Welcome back', 'name="email"', 'name="password"', 'data-password-toggle="password"', 'name="remember"', 'Forgot password?', 'Log in', 'Create an account'], false)
            ->assertDontSee('Showcase Expo')
            ->assertDontSee('Demo Accounts');

        $this->get(route('register'))
            ->assertOk()
            ->assertSeeInOrder([
                'Create your account', 'Register once to access GTAV-M events across all chapters.',
                'name="role"', 'value="attendee"', 'value="speaker"', 'Speakers are assigned',
                'name="first_name"', 'name="last_name"', 'name="email"', 'name="company"', 'name="job_title"', 'name="phone"',
                'name="password"', 'name="password_confirmation"', 'name="terms"', 'Create account', 'Already have an account?',
            ], false)
            ->assertDontSee('value="admin"', false)
            ->assertDontSee('Your pass to every expo')
            ->assertDontSee('Showcase Expo');
    }

    public function test_the_local_log_in_page_lists_the_demo_accounts_folded_under_the_form(): void
    {
        $this->app->detectEnvironment(fn () => 'local');

        $response = $this->get(route('login'))->assertOk();

        $response->assertSeeInOrder(['</form>', '<details class="demo-panel">', 'Demo Accounts &amp; Test Credentials', 'Local only'], false);
        foreach (['admin@gtavm.test', 'manager.apac@gtavm.test', 'attendee@gtavm.test', 'speaker@gtavm.test', 'gate.apac@gtavm.test'] as $email) {
            $response->assertSee('data-demo-email="'.$email.'"', false);
        }
    }

    public function test_the_event_page_counts_down_and_offers_calendar_and_share_actions(): void
    {
        $event = Event::factory()->create([
            'title' => 'Calendar Expo',
            'starts_at' => now()->addDays(10)->setTime(9, 0),
            'ends_at' => now()->addDays(10)->setTime(17, 0),
        ]);
        $start = $event->starts_at->copy()->utc()->format('Ymd\THis\Z');

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('data-countdown="'.$event->starts_at->toIso8601String().'"', false)
            ->assertSee('https://calendar.google.com/calendar/render?action=TEMPLATE&amp;text=Calendar+Expo&amp;dates='.$start, false)
            ->assertSee('data-event-start="'.$start.'"', false)
            ->assertSee('data-calendar-file', false)
            ->assertSee('data-share', false);

        $this->travelTo($event->starts_at->copy()->addHour());
        $this->get(route('events.show', $event))->assertOk()->assertDontSee('data-countdown=', false);
    }

    public function test_guests_see_no_personal_ribbons(): void
    {
        Event::factory()->create();

        $this->get(route('events.index'))
            ->assertOk()
            ->assertViewHas('connections', [])
            ->assertDontSee('You have a pass');
    }

    public function test_pagination_and_home_links_render_their_icons_not_raw_template_code(): void
    {
        $pager = view('partials.pagination', ['paginator' => new LengthAwarePaginator(range(1, 30), 30, 10, 2)])->render();

        $this->assertStringContainsString('rel="next"', $pager);
        $this->assertStringContainsString('<svg class="icon', $pager);
        $this->assertStringNotContainsString('@include', $pager);

        Event::factory()->create();
        $this->get(route('home'))->assertOk()->assertDontSee('@include', false);
    }
}
