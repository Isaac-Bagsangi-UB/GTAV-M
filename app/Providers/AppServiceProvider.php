<?php

namespace App\Providers;

use App\Models\Event;
use App\Models\Material;
use App\Models\Registration;
use App\Models\User;
use App\Support\SignOut;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event as Events;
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

        // Every sign-in to the website (password, remember me, invitation, registration) leaves the "was signed in"
        // marker that lets an expired session be explained and stops one person's queued page reaching the next.
        Events::listen(Login::class, function (Login $event) {
            if ($event->guard === 'web' && $event->user instanceof User) {
                SignOut::markSignedIn($event->user);
            }
        });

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
        // Asking for a reset link: a short burst limit, a cap per inbox (so nobody can flood an address from many
        // networks) and a cap per network (so nobody can try address after address). Counted for every address,
        // registered or not, so hitting a limit tells nothing about accounts. The answer stays on the form.
        RateLimiter::for('password-reset-link', function (Request $request) {
            $email = Str::lower(trim((string) $request->input('email')));
            $tooMany = fn () => back()->withInput()->withErrors([
                'email' => 'Too many reset requests. Please wait a few minutes before trying again.',
            ]);

            return [
                Limit::perMinute(3)->by('burst|'.$email.'|'.$request->ip())->response($tooMany),
                Limit::perHour(6)->by('inbox|'.$email)->response($tooMany),
                Limit::perHour(20)->by('network|'.$request->ip())->response($tooMany),
            ];
        });
        RateLimiter::for('api-token', fn (Request $request) => Limit::perMinute(10)->by($emailAndIp($request)));
        // Each administrator can send or resend 30 invitations an hour, so a stolen session cannot spam inboxes.
        RateLimiter::for('invitations', fn (Request $request) => Limit::perHour(30)->by('invitations|'.$request->user()?->id));
        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        // "Send a new confirmation link": one a minute and six an hour per account, so nobody can flood an inbox.
        RateLimiter::for('verification-email', function (Request $request) {
            $account = 'verification-email|'.($request->user()?->id ?: $request->ip());

            return [
                Limit::perMinute(1)->by($account)->response(fn (Request $request, array $headers) => back()->with('error',
                    'A link was sent less than a minute ago. Please wait '.max(1, (int) ($headers['Retry-After'] ?? 60)).' seconds before asking for another.')),
                Limit::perHour(6)->by($account.'|hour')->response(fn () => back()->with('error',
                    'You have asked for several links in the last hour. Please check your spam folder, or try again later.')),
            ];
        });
        RateLimiter::for('gate', fn (Request $request) => Limit::perMinute(240)->by('gate|'.($request->user()?->id ?: $request->ip())));

        // The confirmation email: who it is for, what it unlocks, and how long the link works.
        VerifyEmail::toMailUsing(function (User $user, string $url): MailMessage {
            return (new MailMessage)
                ->subject('Confirm your email address for '.config('app.name'))
                ->greeting('Hello '.$user->first_name.',')
                ->line('Please confirm that '.$user->email.' is your address. Your '.config('app.name').' account opens once you do.')
                ->action('Confirm my email address', $url)
                ->line('The link works for '.(int) config('auth.verification.expire', 60).' minutes. If it has expired, sign in and ask for a new one.')
                ->line('If you did not create an account, you can ignore this email.');
        });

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
        // Correcting a recorded payment (amount, reference, method) is for administrators only; attendance can be
        // corrected by the event's own managers. Gate staff can do neither.
        Gate::define('correct-payment', fn (User $user, Event $event) => false);
        Gate::define('correct-attendance', fn (User $user, Event $event) => Gate::forUser($user)->allows('manage-event', $event));

        // Speaker proposals: guest speakers send them, the event's chapter managers (and administrators) decide.
        Gate::define('propose-session', fn (User $user, Event $event) => $user->hasRole(User::ROLE_SPEAKER) && $event->isPublic());
        Gate::define('decide-speaker-proposal', fn (User $user, Event $event) => Gate::forUser($user)->allows('manage-event', $event));

        // Opening an event's page or its API record. Public events are open to everyone, guests included; any other
        // event (draft, unpublished, archived) only to its chapter's managers and to people linked to it: ticket
        // holders, its speakers (and speakers still deciding on an invitation) and its assigned gate staff. Seeing an
        // event grants nothing else.
        Gate::define('view-event', fn (?User $user, Event $event) => $event->isPublic() || ($user !== null && (
            Gate::forUser($user)->allows('manage-event', $event)
            || $event->registrations()->where('user_id', $user->id)->exists()
            || $event->speakerInvitations()->whereKey($user->id)->wherePivot('status', '!=', Event::SPEAKER_DECLINED)->exists()
            || $event->staff()->whereKey($user->id)->exists()
        )));

        // Gate staff scan only at events they are explicitly assigned to (event_staff), never their whole chapter.
        Gate::define('scan-event', fn (User $user, Event $event) => $user->hasRole(User::ROLE_GATE)
            && $event->staff()->whereKey($user->id)->exists());

        Gate::define('view-event-attendance', fn (User $user, Event $event) => Gate::forUser($user)->allows('scan-event', $event)
            || ($user->hasRole(User::ROLE_MANAGER) && $user->chapter_id === $event->chapter_id));

        Gate::define('upload-materials', fn (User $user, Event $event) => Gate::forUser($user)->allows('manage-event', $event)
            || ($user->hasRole(User::ROLE_SPEAKER) && $event->speakers()->whereKey($user->id)->exists()));

        // One file: its event's organisers and its own uploader always; anyone else (the event's confirmed speakers and
        // ticket holders) only once it is approved, so a speaker's draft slides stay private until reviewed.
        Gate::define('download-material', fn (User $user, Material $material) => Gate::forUser($user)->allows('manage-event', $material->event)
            || $material->uploaded_by === $user->id
            || ($material->isApproved() && Gate::forUser($user)->allows('access-materials', $material->event)));

        // Workshop materials are released only after the registration status is verified.
        Gate::define('access-materials', fn (User $user, Event $event) => Gate::forUser($user)->allows('upload-materials', $event)
            || $event->registrations()
                ->where('user_id', $user->id)
                ->where('status', Registration::CONFIRMED)
                ->exists());
    }
}
