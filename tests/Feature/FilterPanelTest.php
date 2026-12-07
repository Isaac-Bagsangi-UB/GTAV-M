<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FilterPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_manager_lists_put_their_search_in_a_filter_bar_with_inline_filters(): void
    {
        $admin = User::factory()->admin()->create();
        $chapter = Event::factory()->create()->chapter;

        $pages = [
            route('admin.users.index') => $admin,
            route('admin.audit-log') => $admin,
            route('manage.events.index') => User::factory()->chapterManager($chapter)->create(),
        ];

        foreach ($pages as $url => $user) {
            $this->actingAs($user)->get($url)
                ->assertOk()
                ->assertSeeInOrder(['<form class="toolbar"', 'class="toolbar-search"', 'type="search"', 'class="toolbar-more is-inline"', '<select'], false)
                ->assertSee('data-collapse-below="768"', false)
                ->assertDontSee('class="toolbar-count"', false);
        }
    }

    public function test_a_filter_in_use_is_counted_and_stays_open_on_phones(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.users.index', ['q' => 'smith', 'role' => User::ROLE_SPEAKER]))
            ->assertOk()
            ->assertSee('aria-label="1 in use"', false)
            ->assertDontSee('data-collapse-below="768"', false);
    }

    public function test_the_event_feed_puts_its_filter_bar_under_the_flagship_event(): void
    {
        $event = Event::factory()->create();

        $this->get(route('events.index'))
            ->assertOk()
            ->assertSeeInOrder(['Flagship event', 'class="toolbar-search"', 'aria-label="When"', 'Show filters', 'Hide filters', 'aria-label="Type"', 'name="chapter"', 'name="open"', 'class="ticket-grid"'], false)
            ->assertSee('data-remember="feed-filters"', false)
            ->assertDontSee('class="toolbar-more" open', false)
            ->assertDontSee('class="toolbar-count"', false);

        $this->get(route('events.index', ['chapter' => $event->chapter_id, 'when' => 'week']))
            ->assertOk()
            ->assertSee('aria-label="1 in use"', false)
            ->assertSee('<option value="'.$event->chapter_id.'" selected', false);
    }
}
