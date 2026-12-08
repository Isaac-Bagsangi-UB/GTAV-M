<?php

namespace App\Providers;

use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Paginator::defaultView('partials.pagination');

        // When the site's address is https://, every generated link is https too.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        /*
         | Rate limits. Each limit has its own counter, keyed so that many people sharing one
         | venue Wi-Fi address are never locked out by somebody else's mistakes.
         */
        $emailAndIp = fn (Request $request) => Str::lower((string) $request->input('email')).'|'.$request->ip();
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(6)->by($emailAndIp($request)));
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)->by($emailAndIp($request)));
        RateLimiter::for('api-token', fn (Request $request) => Limit::perMinute(10)->by($emailAndIp($request)));
        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('gate', fn (Request $request) => Limit::perMinute(240)->by('gate|'.($request->user()?->id ?: $request->ip())));

        // One password rule for sign-up, password reset and administrator-created accounts.
        Password::defaults(fn () => Password::min(8)->letters()->numbers());

        // PDFs: embed only the characters actually used (about 1 MB smaller per file), never fetch remote files.
        config([
            'dompdf.options.enable_font_subsetting' => true,
            'dompdf.options.enable_remote' => false,
        ]);

        // dompdf keeps the metrics of the PDF heading font here; a fresh Laravel install has no such folder.
        $pdfFontCache = storage_path('fonts');
        if (! is_dir($pdfFontCache)) {
            @mkdir($pdfFontCache, 0755, true);
        }

        /*
         | Authorization rules. Route middleware ("role:...") decides which
         | area a role may enter; these gates decide which records inside
         | that area a user may touch (e.g. only their own chapter's events).
         */

        // Administrators bypass record checks except scanning, which is reserved for gate staff.
        Gate::before(function (User $user, string $ability): ?bool {
            if ($ability === 'scan-event') {
                return null;
            }

            return $user->isAdmin() ? true : null;
        });

        Gate::define('manage-event', fn (User $user, Event $event) => $user->hasRole(User::ROLE_MANAGER) && $user->chapter_id === $event->chapter_id);

        // Lifecycle actions. Chapter managers may cancel their own events; unpublishing, archiving and permanent
        // deletion are kept for administrators, who pass these checks through Gate::before above.
        Gate::define('cancel-event', fn (User $user, Event $event) => Gate::forUser($user)->allows('manage-event', $event));
        Gate::define('unpublish-event', fn (User $user, Event $event) => false);
        Gate::define('archive-event', fn (User $user, Event $event) => false);
        Gate::define('delete-event', fn (User $user, Event $event) => false);

        // Payments: an event's chapter managers verify or reject them; refunds are for administrators only.
        Gate::define('verify-payment', fn (User $user, Event $event) => Gate::forUser($user)->allows('manage-event', $event));
        Gate::define('process-refund', fn (User $user, Event $event) => false);

        // Opening an event's page or its API record. Public events are open to everyone, guests included; any other
        // event (draft, unpublished, archived) only to its chapter's managers and to people linked to it: ticket
        // holders, its speakers and its assigned gate staff. Seeing an event grants nothing else.
        Gate::define('view-event', fn (?User $user, Event $event) => $event->isPublic() || ($user !== null && (
            Gate::forUser($user)->allows('manage-event', $event)
            || $event->registrations()->where('user_id', $user->id)->exists()
            || $event->speakers()->whereKey($user->id)->exists()
            || $event->staff()->whereKey($user->id)->exists()
        )));

        // Gate staff scan only at events they are explicitly assigned to (event_staff), never their whole chapter.
        Gate::define('scan-event', fn (User $user, Event $event) => $user->hasRole(User::ROLE_GATE)
            && $event->staff()->whereKey($user->id)->exists());

        Gate::define('view-event-attendance', fn (User $user, Event $event) => Gate::forUser($user)->allows('scan-event', $event)
            || ($user->hasRole(User::ROLE_MANAGER) && $user->chapter_id === $event->chapter_id));

        Gate::define('upload-materials', fn (User $user, Event $event) => Gate::forUser($user)->allows('manage-event', $event)
            || ($user->hasRole(User::ROLE_SPEAKER) && $event->speakers()->whereKey($user->id)->exists()));

        // Workshop materials are released only after the registration status is verified.
        Gate::define('access-materials', fn (User $user, Event $event) => Gate::forUser($user)->allows('upload-materials', $event)
            || $event->registrations()
                ->where('user_id', $user->id)
                ->where('status', Registration::CONFIRMED)
                ->exists());
    }
}
