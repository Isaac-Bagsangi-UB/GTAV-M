<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Material;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationConfirmed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendeeDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendees_land_on_their_dashboard_and_other_roles_cannot_open_it(): void
    {
        $attendee = User::factory()->create(['first_name' => 'Amara']);

        $this->actingAs($attendee)->get('/dashboard')->assertRedirectToRoute('attendee.dashboard');
        $this->actingAs($attendee)->get(route('attendee.dashboard'))->assertOk()->assertSee('Welcome back, Amara!');

        $staff = User::factory()->gateStaff(Event::factory()->create()->chapter)->create();
        $this->actingAs($staff)->get(route('attendee.dashboard'))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get(route('attendee.tickets'))->assertForbidden();
    }

    public function test_summary_cards_count_only_active_registrations_and_valid_tickets(): void
    {
        $attendee = User::factory()->create();
        Registration::factory()->for($attendee)->create();                                                     // valid ticket, upcoming
        Registration::factory()->for($attendee)->pendingPayment()->create();                                   // holds a seat, no ticket yet
        Registration::factory()->for($attendee)->cancelled()->create();                                        // not counted
        Registration::factory()->for($attendee)->for(Event::factory()->cancelled())->create();                 // event cancelled: void
        Registration::factory()->for($attendee)->for(Event::factory()->ended())->checkedIn()->create();        // certificate
        Registration::factory()->for($attendee)->for(Event::factory()->ended())->create();                     // missed
        Registration::factory()->count(3)->create();                                                           // someone else's

        $counts = $this->actingAs($attendee)->get(route('attendee.dashboard'))->assertOk()->viewData('counts');

        $this->assertSame(['registrations' => 4, 'tickets' => 1, 'certificates' => 1, 'upcoming' => 2], $counts);
    }

    public function test_participation_is_computed_from_attendance_records_and_absent_until_an_event_ends(): void
    {
        $newcomer = User::factory()->create();
        $this->actingAs($newcomer)->get(route('attendee.dashboard'))
            ->assertSee('Your participation appears here after your first event.');

        $regular = User::factory()->create();
        Registration::factory()->for($regular)->for(Event::factory()->ended())->checkedIn()->create();
        Registration::factory()->for($regular)->for(Event::factory()->ended())->checkedIn()->create();
        Registration::factory()->for($regular)->for(Event::factory()->ended())->create();

        $response = $this->actingAs($regular)->get(route('attendee.dashboard'));
        $this->assertSame(67, $response->viewData('participation')['rate']);
        $response->assertSee('Attended 2 of 3 past events (67 percent)', false);
    }

    public function test_cancelled_events_show_a_notice_with_the_refund_option(): void
    {
        $registration = Registration::factory()->for(Event::factory()->cancelled())->create();

        $this->actingAs($registration->user)->get(route('attendee.dashboard'))
            ->assertSee($registration->event->title.' was cancelled')
            ->assertSee('is no longer valid')
            ->assertSee('You can ask for a refund of $150.00.');
    }

    public function test_the_dashboard_shows_only_the_attendees_own_events_and_updates(): void
    {
        $attendee = User::factory()->create();
        $mine = Registration::factory()->for($attendee)->create();
        $theirs = Registration::factory()->create();
        $theirs->user->notify(new RegistrationConfirmed($theirs->load('event')));

        $this->actingAs($attendee)->get(route('attendee.dashboard'))
            ->assertSee($mine->event->title)
            ->assertDontSee($theirs->event->title)
            ->assertSee('No updates yet.');
    }

    public function test_tickets_certificates_and_materials_pages_list_only_what_applies(): void
    {
        $attendee = User::factory()->create();
        $valid = Registration::factory()->for($attendee)->create();
        $void = Registration::factory()->for($attendee)->for(Event::factory()->cancelled())->create();
        $attended = Registration::factory()->for($attendee)->for(Event::factory()->ended())->checkedIn()->create();
        $material = Material::factory()->for($valid->event)->create(['title' => 'Keynote deck']);
        $hidden = Material::factory()->for(Registration::factory()->create()->event)->create(['title' => 'Someone else deck']);

        $this->actingAs($attendee)->get(route('attendee.tickets'))
            ->assertOk()->assertSee($valid->reference_code)->assertDontSee($void->reference_code)->assertDontSee($attended->reference_code);
        $this->actingAs($attendee)->get(route('attendee.certificates'))
            ->assertOk()->assertSee($attended->reference_code)->assertDontSee($valid->reference_code);
        $this->actingAs($attendee)->get(route('attendee.materials'))
            ->assertOk()->assertSee($material->title)->assertDontSee($hidden->title);
    }
}
