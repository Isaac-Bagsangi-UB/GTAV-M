<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountInvitation;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\User;
use App\Rules\DeliverableEmail;
use App\Support\AccountInvitations;
use App\Support\UserManagementSummary;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Invitations are kept apart from accounts: sending one creates no account, and the Invitations tab lists them with
 * their own status (pending, accepted, cancelled, expired). The rules (no invitation to an address with an account or
 * an invitation already pending, a valid role and chapter) live in AccountInvitations.
 */
class UserInvitationController extends Controller
{
    public function __construct(private AccountInvitations $invitations) {}

    public function index(Request $request, UserManagementSummary $summary): View
    {
        $status = array_key_exists((string) $request->input('status'), AccountInvitation::STATUSES) ? $request->input('status') : null;
        $term = trim((string) $request->input('q'));

        $invitations = AccountInvitation::with('chapter', 'inviter', 'user')
            ->when($status, fn ($q) => $q->currentlyIn($status))
            ->when(array_key_exists((string) $request->input('role'), User::ROLES), fn ($q) => $q->where('role', $request->input('role')))
            ->when($term !== '', function ($q) use ($term) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($term)).'%';
                $q->where(fn ($w) => $w->where('email', 'like', $like)->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like));
            })
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('admin.invitations.index', [
            'invitations' => $invitations,
            'tab' => 'invitations',
        ] + $summary->build());
    }

    public function create(): View
    {
        return view('admin.invitations.create', [
            'chapters' => Chapter::where('status', Chapter::ACTIVE)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => User::normalizeEmail($request->string('email')->toString())]);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => ['bail', 'required', 'email', 'max:255', new DeliverableEmail],
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
            'chapter_id' => [Rule::excludeIf(! in_array($request->input('role'), User::CHAPTER_ROLES, true)), 'required', 'integer'],
        ], ['chapter_id.required' => 'Choose the chapter this person will manage or scan for.']);

        [$invitation, $sent] = $this->invitations->invite($data + ['chapter_id' => null], $request->user());

        return redirect()->route('admin.invitations.show', $invitation)->with(...match ($sent) {
            AccountInvitations::SENT => ['success', 'Invitation sent to '.$invitation->email.'. Their account is created when they accept it.'],
            default => ['error', 'The invitation was saved, but the email could not be sent. Check the mail settings, then use "Resend".'],
        });
    }

    public function show(AccountInvitation $invitation): View
    {
        $invitation->load('chapter', 'inviter', 'closer', 'user');

        return view('admin.invitations.show', [
            'invitation' => $invitation,
            'otherInvitations' => AccountInvitation::with('inviter')->where('email', $invitation->email)->whereKeyNot($invitation->id)->latest('id')->get(),
            'history' => AuditLog::with('user')->where('subject_type', 'AccountInvitation')->where('subject_id', $invitation->id)->latest('id')->get(),
            'existingAccount' => User::where('email', $invitation->email)->first(),
        ]);
    }

    public function resend(Request $request, AccountInvitation $invitation): RedirectResponse
    {
        return back()->with(...match ($this->invitations->resend($invitation, $request->user())) {
            AccountInvitations::SENT => ['success', 'A new invitation was emailed to '.$invitation->email.'. Earlier links no longer work.'],
            AccountInvitations::THROTTLED => ['error', 'This invitation was sent less than a minute ago. Wait a moment before sending it again.'],
            default => ['error', 'The invitation email could not be sent. Check the mail settings and try again.'],
        });
    }

    public function cancel(Request $request, AccountInvitation $invitation): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $this->invitations->close($invitation, AccountInvitation::CANCELLED, $request->user(), $data['reason'] ?? null);

        return back()->with('success', 'The invitation to '.$invitation->email.' is cancelled. Its link no longer works.');
    }

    public function expire(Request $request, AccountInvitation $invitation): RedirectResponse
    {
        $this->invitations->close($invitation, AccountInvitation::EXPIRED, $request->user());

        return back()->with('success', 'The invitation to '.$invitation->email.' has expired now. You can resend it later.');
    }
}
