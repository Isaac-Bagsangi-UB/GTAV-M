<?php

namespace App\Support;

use App\Models\AccountInvitation;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\User;
use App\Notifications\AccountInvitation as InvitationEmail;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Administrator invitations, from sending to acceptance. Every rule lives here, so the admin pages and the acceptance
 * page cannot disagree:
 *
 *  - an address with an account, or with an invitation already pending, gets no new invitation;
 *  - the role and chapter are checked when sending and again when accepting (a chapter can close in between);
 *  - no account exists until the person accepts; accepting creates it (or activates an old-style pending account);
 *  - the link's token is shown only in the email: stored as a hash, single use, expiring, never logged.
 */
class AccountInvitations
{
    public const SENT = 'sent';

    public const THROTTLED = 'throttled';

    public const FAILED = 'failed';

    /**
     * Records a new invitation and emails it.
     *
     * @param  array{first_name: string, last_name: string, email: string, role: string, chapter_id?: int|null}  $data
     * @return array{0: AccountInvitation, 1: self::SENT|self::FAILED}
     *
     * @throws ValidationException when the address already has an account or a pending invitation
     */
    public function invite(array $data, User $invitedBy): array
    {
        $email = User::normalizeEmail($data['email']);
        $this->assertAssignmentIsValid($data['role'], $data['chapter_id'] ?? null);

        try {
            $invitation = DB::transaction(function () use ($data, $email, $invitedBy) {
                $this->assertNoAccount($email);
                $this->closeLapsedInvitations($email);
                if (AccountInvitation::where('pending_email', $email)->exists()) {
                    throw ValidationException::withMessages(['email' => 'An invitation to '.$email.' is already pending. Resend it from the Invitations tab instead of sending another.']);
                }

                $invitation = new AccountInvitation([
                    'email' => $email,
                    'first_name' => $data['first_name'],
                    'last_name' => $data['last_name'],
                    'role' => $data['role'],
                    'chapter_id' => in_array($data['role'], User::CHAPTER_ROLES, true) ? ($data['chapter_id'] ?? null) : null,
                ]);
                $invitation->forceFill(['status' => AccountInvitation::PENDING, 'pending_email' => $email, 'invited_by' => $invitedBy->id])->save();

                return $invitation;
            });
        } catch (UniqueConstraintViolationException) {
            // Another administrator invited the same address a moment ago: the database kept only one.
            throw ValidationException::withMessages(['email' => 'An invitation to '.$email.' is already pending. Resend it from the Invitations tab instead of sending another.']);
        }

        AuditLog::record('invitation.created', 'Invited '.$email.' as '.$invitation->roleLabel().($invitation->chapter ? ' ('.$invitation->chapter->name.')' : ''),
            subject: $invitation, new: ['role' => $invitation->roleLabel(), 'chapter' => $invitation->chapter?->name ?? 'No chapter']);

        return [$invitation, $this->deliver($invitation, $invitedBy)];
    }

    /**
     * Sends a pending or expired invitation again with a new link; the previous link stops working.
     *
     * @return self::SENT|self::THROTTLED|self::FAILED
     *
     * @throws ValidationException when the invitation is closed or the address now has an account
     */
    public function resend(AccountInvitation $invitation, User $by): string
    {
        if (! $invitation->canBeResent()) {
            throw ValidationException::withMessages(['invitation' => 'This invitation was '.strtolower($invitation->statusLabel()).' and cannot be sent again. Send a new invitation instead.']);
        }
        $this->assertNoAccount($invitation->email, except: $invitation->user_id);
        $this->assertAssignmentIsValid($invitation->role, $invitation->chapter_id);

        $throttle = (int) config('auth.invitations.throttle', 60);
        if ($invitation->isPending() && $invitation->last_sent_at?->gt(now()->subSeconds($throttle))) {
            return self::THROTTLED;
        }

        try {
            $invitation->forceFill(['status' => AccountInvitation::PENDING, 'pending_email' => $invitation->email, 'closed_at' => null, 'closed_by' => null, 'closed_reason' => null])->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['invitation' => 'Another invitation to '.$invitation->email.' is already pending.']);
        }

        AuditLog::record('invitation.resent', 'Resent the invitation to '.$invitation->email, subject: $invitation);

        return $this->deliver($invitation, $by);
    }

    /** Closes a pending invitation: its link stops working at once. Cancelled and expired invitations stay in the history. */
    public function close(AccountInvitation $invitation, string $status, User $by, ?string $reason = null): void
    {
        if (! $invitation->isPending()) {
            throw ValidationException::withMessages(['invitation' => 'Only a pending invitation can be '.($status === AccountInvitation::CANCELLED ? 'cancelled' : 'expired').'.']);
        }

        $invitation->forceFill([
            'status' => $status,
            'pending_email' => null,
            'token_hash' => null,
            'expires_at' => $status === AccountInvitation::EXPIRED ? now() : $invitation->expires_at,
            'closed_at' => now(),
            'closed_by' => $by->id,
            'closed_reason' => $reason,
        ])->save();

        $verb = $status === AccountInvitation::CANCELLED ? 'Cancelled' : 'Expired';
        AuditLog::record('invitation.'.$status, $verb.' the invitation to '.$invitation->email, subject: $invitation,
            old: ['status' => 'Pending'], new: array_filter(['status' => $verb, 'reason' => $reason]));
    }

    /** The invitation a link belongs to, if that link can still be used. */
    public function findUsable(string $token): ?AccountInvitation
    {
        $invitation = AccountInvitation::with('chapter', 'user')->where('token_hash', AccountInvitation::hashToken($token))->first();

        return $invitation?->isUsable() ? $invitation : null;
    }

    /**
     * Accepts an invitation: creates the account (or activates the old-style pending account it belongs to) with the
     * chosen password. Opening the emailed link proves the person owns the address, so it counts as verified.
     *
     * @throws ValidationException when the link no longer works or the assignment is no longer valid
     */
    public function accept(string $token, string $password): User
    {
        try {
            [$user, $invitation] = DB::transaction(function () use ($token, $password) {
                $invitation = AccountInvitation::where('token_hash', AccountInvitation::hashToken($token))->lockForUpdate()->first();
                if ($invitation === null || ! $invitation->isUsable()) {
                    throw ValidationException::withMessages(['token' => 'This invitation link is invalid or has expired. Ask your administrator to send a new one.']);
                }
                $this->assertAssignmentIsValid($invitation->role, $invitation->chapter_id, forAcceptance: true);
                $this->assertNoAccount($invitation->email, except: $invitation->user_id, forAcceptance: true);

                $user = $invitation->user ?? new User([
                    'first_name' => $invitation->first_name,
                    'last_name' => $invitation->last_name,
                    'email' => $invitation->email,
                    'role' => $invitation->role,
                    'chapter_id' => $invitation->chapter_id,
                ]);
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                    'email_verified_at' => now(),
                    'invited_at' => $user->invited_at ?? $invitation->created_at,
                    'invited_by' => $user->invited_by ?? $invitation->invited_by,
                ])->save();

                $invitation->forceFill([
                    'status' => AccountInvitation::ACCEPTED,
                    'pending_email' => null,
                    'token_hash' => null,
                    'user_id' => $user->id,
                    'accepted_at' => now(),
                ])->save();

                return [$user, $invitation];
            });
        } catch (UniqueConstraintViolationException) {
            // The address got an account (another tab, another request) between the check and the save.
            throw ValidationException::withMessages(['token' => 'An account with this email address already exists. Log in instead.']);
        }

        event(new Verified($user));
        AuditLog::record('invitation.accepted', 'Invitation accepted: '.$user->email.' set a password and joined as '.$user->roleLabel(), $user, subject: $invitation);

        return $user;
    }

    /**
     * Emails a new link. When the mail server refuses, the invitation stays pending with no working link, so the
     * administrator can resend it; the token is never written to a log.
     *
     * @return self::SENT|self::FAILED
     */
    private function deliver(AccountInvitation $invitation, User $by): string
    {
        $token = Str::random(64);
        $invitation->forceFill([
            'token_hash' => AccountInvitation::hashToken($token),
            'expires_at' => now()->addMinutes((int) config('auth.invitations.expire', 4320)),
            'last_sent_at' => now(),
            'sent_count' => $invitation->sent_count + 1,
        ])->save();

        try {
            Notification::route('mail', $invitation->email)->notify(new InvitationEmail($invitation->loadMissing('chapter', 'inviter'), $token));
        } catch (Throwable $e) {
            $invitation->forceFill(['token_hash' => null])->save();
            Log::error('Account invitation email could not be sent.', ['invitation_id' => $invitation->id, 'error' => $e::class, 'message' => $e->getMessage()]);
            AuditLog::record('invitation.delivery_failed', 'The invitation email to '.$invitation->email.' could not be sent', $by, AuditLog::FAILED, $invitation);

            return self::FAILED;
        }

        return self::SENT;
    }

    /** Pending invitations whose link has run out are marked expired, freeing the address for a new invitation. */
    private function closeLapsedInvitations(string $email): void
    {
        AccountInvitation::where('pending_email', $email)->where('expires_at', '<=', now())
            ->update(['status' => AccountInvitation::EXPIRED, 'pending_email' => null, 'token_hash' => null, 'updated_at' => now()]);
    }

    /**
     * @param  int|null  $except  the old-style pending account an invitation activates, which does not count
     */
    private function assertNoAccount(string $email, ?int $except = null, bool $forAcceptance = false): void
    {
        $exists = User::where('email', $email)->when($except, fn ($q) => $q->whereKeyNot($except))->exists();
        if ($exists) {
            throw ValidationException::withMessages([$forAcceptance ? 'token' : 'email' => $forAcceptance
                ? 'An account with this email address already exists. Log in instead.'
                : 'An account with '.$email.' already exists. Change its role or chapter from the account instead of inviting it again.']);
        }
    }

    /** The role must exist and a chapter-scoped role needs an active chapter. */
    private function assertAssignmentIsValid(string $role, ?int $chapterId, bool $forAcceptance = false): void
    {
        $field = $forAcceptance ? 'token' : 'chapter_id';
        if (! array_key_exists($role, User::ROLES)) {
            throw ValidationException::withMessages([$forAcceptance ? 'token' : 'role' => 'Choose a valid role.']);
        }
        if (! in_array($role, User::CHAPTER_ROLES, true)) {
            return;
        }
        if ($chapterId === null || ! Chapter::whereKey($chapterId)->where('status', Chapter::ACTIVE)->exists()) {
            throw ValidationException::withMessages([$field => $forAcceptance
                ? 'The chapter this invitation is for is no longer active. Ask your administrator to send a new invitation.'
                : 'Choose an active chapter. Inactive and archived chapters take on no new accounts.']);
        }
    }
}
