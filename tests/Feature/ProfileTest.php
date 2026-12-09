<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    /** A real image from tests/Fixtures (this PHP has no GD, so pictures cannot be generated). */
    private function picture(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, file_get_contents(base_path('tests/Fixtures/'.$name)));
    }

    public function test_signed_in_pages_have_a_sidebar_menu_and_a_folding_account_menu(): void
    {
        $user = User::factory()->create(['first_name' => 'Jordan', 'last_name' => 'Reyes']);

        $this->actingAs($user)->get(route('events.index'))
            ->assertOk()
            ->assertSee('<body class="has-sidebar">', false)
            ->assertSeeInOrder(['<aside class="sidebar" id="nav-links"', 'My events', 'My registrations', 'Discover', 'Browse events', 'Need a hand?', '</aside>',
                'class="brand"', 'id="nav-toggle"', '<details class="nav-profile"', 'aria-label="Account menu for Jordan Reyes"', 'class="avatar avatar-sm"', 'Jordan Reyes', 'href="'.route('profile.edit').'"', 'action="'.route('logout').'"', '</header>'], false);

        $this->get(route('profile.edit'))->assertOk()->assertSee('My profile')->assertSee($user->email);
    }

    public function test_guests_cannot_open_a_profile(): void
    {
        $this->get(route('profile.edit'))->assertRedirectToRoute('login');
        $this->get(route('profile.photo'))->assertRedirectToRoute('login');
    }

    public function test_people_update_their_details_but_not_their_role(): void
    {
        $user = User::factory()->create(['company' => 'Old Co']);

        $this->actingAs($user)->put(route('profile.update'), [
            'first_name' => 'Ana', 'last_name' => 'Cruz', 'email' => $user->email,
            'company' => 'New Freight Co', 'job_title' => 'Buyer', 'phone' => '+63 900 000 0000',
            'role' => User::ROLE_ADMIN, 'chapter_id' => Chapter::factory()->create()->id,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $user->refresh();
        $this->assertSame('Ana Cruz', $user->name);
        $this->assertSame('New Freight Co', $user->company);
        $this->assertSame(User::ROLE_ATTENDEE, $user->role);
        $this->assertNull($user->chapter_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'profile.updated', 'user_id' => $user->id]);
    }

    public function test_changing_the_email_needs_the_current_password_and_a_free_address(): void
    {
        $user = User::factory()->create();
        $taken = User::factory()->create();
        $details = ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'company' => $user->company];

        $this->actingAs($user)->put(route('profile.update'), $details + ['email' => 'new@example.com'])
            ->assertSessionHasErrorsIn('details', 'current_password');
        $this->actingAs($user)->put(route('profile.update'), $details + ['email' => $taken->email, 'current_password' => 'password'])
            ->assertSessionHasErrorsIn('details', 'email');

        $this->actingAs($user)->put(route('profile.update'), $details + ['email' => 'new@example.com', 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertSame('new@example.com', $user->fresh()->email);
    }

    public function test_changing_the_password_needs_the_current_one(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('profile.password'), [
            'current_password' => 'wrong-password', 'password' => 'newpass123', 'password_confirmation' => 'newpass123',
        ])->assertSessionHasErrorsIn('password', 'current_password');

        $this->actingAs($user)->put(route('profile.password'), [
            'current_password' => 'password', 'password' => 'newpass123', 'password_confirmation' => 'newpass123',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('newpass123', $user->fresh()->password));
    }

    public function test_a_profile_picture_is_uploaded_shown_replaced_and_removed(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('profile.photo.update'), ['photo' => $this->picture('venue-small.jpg')])
            ->assertSessionHasNoErrors();
        $first = $user->fresh()->photo_path;
        Storage::disk('local')->assertExists($first);
        $this->assertStringStartsWith("profile-photos/{$user->id}/", $first);

        $this->actingAs($user->fresh())->get(route('events.index'))->assertSee($user->fresh()->photoUrl(), false);
        $this->get(route('profile.photo'))->assertOk()->assertHeader('Cache-Control', 'max-age=604800, private');

        $this->actingAs($user)->post(route('profile.photo.update'), ['photo' => $this->picture('venue.jpg')]);
        Storage::disk('local')->assertMissing($first);

        $this->actingAs($user)->delete(route('profile.photo.destroy'))->assertSessionHas('success');
        $this->assertNull($user->fresh()->photo_path);
        $this->actingAs($user->fresh())->get(route('profile.photo'))->assertNotFound();
    }

    public function test_only_real_images_of_a_sensible_size_are_accepted(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        foreach ([
            UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            $this->picture('avatar-tiny.png'),
            $this->picture('venue.jpg')->size(3000),
            UploadedFile::fake()->createWithContent('me.jpg', '<?php echo "not an image";'),
        ] as $file) {
            $this->actingAs($user)->post(route('profile.photo.update'), ['photo' => $file])
                ->assertSessionHasErrorsIn('photo', 'photo');
        }

        $this->assertNull($user->fresh()->photo_path);
    }

    public function test_people_only_ever_see_their_own_picture(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $this->actingAs($owner)->post(route('profile.photo.update'), ['photo' => $this->picture('venue-small.jpg')]);

        $this->actingAs(User::factory()->create())->get(route('profile.photo'))->assertNotFound();
    }

    public function test_guests_keep_the_top_menu_bar(): void
    {
        $this->get(route('events.index'))
            ->assertOk()
            ->assertDontSee('class="sidebar"', false)
            ->assertSeeInOrder(['class="brand"', '<nav class="nav-links" id="nav-links"', 'Browse events', 'Log in', 'Create account', '</header>'], false);
    }

    public function test_the_sidebar_fold_button_sits_beside_the_logo_and_is_applied_before_paint(): void
    {
        $this->actingAs(User::factory()->create())->get(route('events.index'))
            ->assertOk()
            ->assertSee("localStorage.getItem('gtavm.sidebar')", false)
            ->assertSeeInOrder(['<div class="sidebar-top">', 'class="sidebar-brand"', 'data-sidebar-collapse', 'Collapse menu', '</div>', 'class="sidebar-nav"'], false);
    }
}
