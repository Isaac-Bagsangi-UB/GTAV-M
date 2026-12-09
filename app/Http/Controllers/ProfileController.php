<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\EmailVerificationController;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Rules\DeliverableEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every signed-in person's own profile: their picture, their contact and work details, and their password.
 * Role and chapter are shown but only an administrator can change them.
 */
class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        return view('profile.edit', ['user' => $request->user()->load('chapter')]);
    }

    /** Name, contact and work details. Changing the email address needs the current password. */
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $request->merge(['email' => User::normalizeEmail($request->string('email')->toString())]);

        $data = $request->validateWithBag('details', [
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => ['bail', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id),
                Rule::when($request->input('email') !== $user->email, [new DeliverableEmail])],
            'company' => [Rule::requiredIf($user->hasRole(User::ROLE_ATTENDEE, User::ROLE_SPEAKER)), 'nullable', 'string', 'max:160'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'current_password' => [Rule::requiredIf(fn () => mb_strtolower((string) $request->input('email')) !== mb_strtolower($user->email)), 'nullable', 'current_password'],
        ], [
            'current_password.required' => 'Enter your current password to change your email address.',
        ]);

        $user->fill(collect($data)->except('current_password')->all());

        if (! $user->isDirty()) {
            return back()->with('success', 'Nothing changed.');
        }

        $changed = array_keys($user->getDirty());
        $oldEmail = $user->getOriginal('email');
        $emailChanged = $user->isDirty('email');
        if ($emailChanged) {
            // A new address must be confirmed again before the account can be used. Someone signed in has finished
            // setting up, so the old "invited, not set up yet" marker is cleared too (it also reads email_verified_at)
            // and the account stays active; invited_by still records who invited them.
            $user->email_verified_at = null;
            $user->invited_at = null;
        }
        $user->save();
        AuditLog::record('profile.updated', $user->email.' updated their profile ('.implode(', ', $changed).')', $user);

        if (! $emailChanged) {
            return back()->with('success', 'Your details are saved.');
        }

        AuditLog::record('profile.email_changed', 'Sign-in email changed from '.$oldEmail.' to '.$user->email, $user,
            old: ['email' => $oldEmail], new: ['email' => $user->email]);
        $user->notify(new SecurityAlert('Your sign-in email was changed', 'Changed to '.$user->email.' on '.now()->format('M j, Y \a\t g:i A').'. If this was not you, contact an administrator now.', route('profile.edit'), 'Review my account'));

        return EmailVerificationController::sendLink($user)
            ? redirect()->route('verification.notice')->with('status', 'Your details are saved. Confirm your new address from the link we emailed to it.')
            : redirect()->route('verification.notice')->with('error', 'Your details are saved, but the confirmation email could not be sent. Use "Send a new link" in a few minutes.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $request->validateWithBag('password', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $request->user();
        $user->update(['password' => $request->input('password')]);
        AuditLog::record('profile.password_changed', $user->email.' changed their password', $user);
        // Shown on every device the person is signed in on, so a change they did not make is noticed at once.
        $user->notify(new SecurityAlert('Your password was changed', 'Changed on '.now()->format('M j, Y \a\t g:i A').'. If this was not you, reset your password now and contact an administrator.', route('profile.edit'), 'Review my account'));

        return back()->with('success', 'Your password is changed.');
    }

    /** A square-ish photo of at least 96 × 96 pixels, at most 2 MB, kept on the private disk. */
    public function updatePhoto(Request $request): RedirectResponse
    {
        $request->validateWithBag('photo', [
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=96,min_height=96'],
        ], [
            'photo.dimensions' => 'The picture must be at least 96 × 96 pixels.',
            'photo.max' => 'The picture must be 2 MB or smaller.',
        ]);

        $user = $request->user();
        $oldPath = $user->photo_path;

        $user->forceFill(['photo_path' => $request->file('photo')->store('profile-photos/'.$user->id, 'local')])->save();
        if ($oldPath) {
            Storage::disk('local')->delete($oldPath);
        }
        AuditLog::record('profile.photo_uploaded', $user->email.' uploaded a profile picture', $user);

        return back()->with('success', 'Your profile picture is updated.');
    }

    public function destroyPhoto(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->photo_path) {
            Storage::disk('local')->delete($user->photo_path);
            $user->forceFill(['photo_path' => null])->save();
            AuditLog::record('profile.photo_removed', $user->email.' removed their profile picture', $user);
        }

        return back()->with('success', 'Your profile picture is removed.');
    }

    /** Streams the signed-in person's own picture. */
    public function photo(Request $request): StreamedResponse
    {
        $path = $request->user()->photo_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
