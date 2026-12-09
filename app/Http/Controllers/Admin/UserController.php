<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\DuplicateReview;
use App\Models\User;
use App\Notifications\AccountAccessChanged;
use App\Notifications\AccountStatusChanged;
use App\Support\AccountFootprint;
use App\Support\DuplicateAccounts;
use App\Support\UserManagementSummary;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Global Event Administrators manage access, not people's personal details: they invite people, assign roles and
 * chapters, suspend, deactivate and reactivate accounts, send password reset links and review possible duplicates.
 * Names, contact details and passwords belong to the account holder, who changes them from their own profile.
 *
 * Accounts are never deleted or merged, so registrations, payments, attendance, certificates and the audit trail
 * stay intact. Every change of access is recorded in the audit log with who made it and why.
 */
class UserController extends Controller
{
    /** The statuses the All users tab can show; deactivated accounts have their own tab. */
    private const LISTED_STATUSES = [User::STATUS_ACTIVE, User::STATUS_SUSPENDED, User::STATUS_PENDING];

    private const REASON_RULE = ['string', 'min:5', 'max:500'];

    public function __construct(private UserManagementSummary $summary) {}

    public function index(Request $request): View
    {
        $users = $this->filtered($request, User::query()->whereNull('deactivated_at'), allowStatus: true);

        return view('admin.users.index', [
            'users' => $users,
            'tab' => 'users',
            'statuses' => array_intersect_key(User::STATUSES, array_flip(self::LISTED_STATUSES)),
        ] + $this->summary->build());
    }

    public function deactivated(Request $request): View
    {
        $users = $this->filtered($request, User::query()->whereNotNull('deactivated_at'), allowStatus: false);

        return view('admin.users.index', ['users' => $users, 'tab' => 'deactivated', 'statuses' => []] + $this->summary->build());
    }

    public function show(User $user, DuplicateAccounts $duplicates): View
    {
        $user->load('chapter', 'inviter');

        return view('admin.users.show', [
            'user' => $user,
            'footprint' => AccountFootprint::for($user),
            'lastSignIn' => AccountFootprint::lastSignIn($user),
            'history' => $this->historyOf($user),
            'invitations' => $user->accountInvitations()->with('inviter', 'closer')->get(),
            'duplicates' => $duplicates->pairs()->filter(fn (array $pair) => $pair['first']->is($user) || $pair['second']->is($user))->values(),
        ]);
    }

    public function edit(User $user): View
    {
        return view('admin.users.form', [
            'user' => $user->load('chapter'),
            'chapters' => $this->assignableChapters($user),
        ]);
    }

    /**
     * Only the role and chapter can be changed here; everything else is the account holder's. A change needs a
     * reason, which goes into the audit log.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        $role = (string) $request->input('role');
        if ($user->is($request->user()) && $role !== User::ROLE_ADMIN) {
            return back()->withInput()->with('error', 'You cannot remove your own administrator role. Ask another administrator.');
        }
        $chapterId = in_array($role, User::CHAPTER_ROLES, true) ? ($request->integer('chapter_id') ?: null) : null;
        $changes = $role !== $user->role || $chapterId !== $user->chapter_id;

        $data = $request->validate([
            ...$this->accessRules($request, $user),
            'reason' => [Rule::requiredIf($changes), 'nullable', ...self::REASON_RULE],
        ], $this->accessMessages() + ['reason.required' => 'Give a reason for the change. It is kept in the audit log.']);

        if ($user->isAdmin() && $data['role'] !== User::ROLE_ADMIN) {
            $this->assertNotLastAdministrator($user, 'change the role of');
        }
        if (! $changes) {
            return redirect()->route('admin.users.show', $user)->with('success', 'Nothing changed.');
        }

        $before = $this->accessSnapshot($user);
        $user->forceFill(['role' => $data['role'], 'chapter_id' => $chapterId])->save();
        $after = $this->accessSnapshot($user->load('chapter'));
        $changed = array_keys(array_diff_assoc($after, $before));

        AuditLog::record(
            'user.updated',
            'Changed '.implode(' and ', $changed).' for '.$user->email.': '.$data['reason'],
            subject: $user,
            old: array_intersect_key($before, array_flip($changed)),
            new: array_intersect_key($after, array_flip($changed)) + ['reason' => $data['reason']],
        );
        $user->notify(new AccountAccessChanged($user->roleLabel(), $user->chapter?->name, $data['reason']));

        return redirect()->route('admin.users.show', $user)->with('success', 'Access updated for '.$user->name.'.');
    }

    /** A temporary block with a reason: the person is signed out and cannot sign in until reactivated. */
    public function suspend(Request $request, User $user): RedirectResponse
    {
        $this->assertCanBlock($request, $user, 'suspend');
        $data = $request->validate(['reason' => ['required', ...self::REASON_RULE]], ['reason.required' => 'Give a reason for the suspension.']);
        if ($user->accountStatus() !== User::STATUS_ACTIVE) {
            return back()->with('error', 'Only an active account can be suspended. This one is '.strtolower($user->statusLabel()).'.');
        }

        $user->forceFill(['suspended_at' => now(), 'status_reason' => $data['reason'], 'remember_token' => Str::random(60)])->save();
        $user->tokens()->delete();
        AuditLog::record('user.suspended', 'Suspended account '.$user->email.': '.$data['reason'], subject: $user,
            old: ['status' => 'Active'], new: ['status' => 'Suspended', 'reason' => $data['reason']]);
        $user->notify(new AccountStatusChanged(AccountStatusChanged::SUSPENDED, $data['reason']));

        return back()->with('success', $user->name.' is suspended and has been signed out everywhere.');
    }

    /** Signs the person out everywhere and stops them signing in again, keeping everything they did. */
    public function deactivate(Request $request, User $user): RedirectResponse
    {
        $this->assertCanBlock($request, $user, 'deactivate');
        $data = $request->validate(['reason' => ['required', ...self::REASON_RULE]], ['reason.required' => 'Give a reason for the deactivation.']);
        if ($user->isDeactivated()) {
            return back()->with('error', $user->name.' is already deactivated.');
        }

        $this->deactivateAccount($user, $data['reason']);

        return back()->with('success', $user->name.' has been deactivated and can no longer sign in. Their history is kept.');
    }

    /** Lifts a suspension or a deactivation, restoring the same role, chapter and history. */
    public function reactivate(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', ...self::REASON_RULE]]);
        if (! $user->isDeactivated() && ! $user->isSuspended()) {
            return back()->with('error', $user->name.' is not suspended or deactivated.');
        }

        $reason = $data['reason'] ?? null;
        $before = $user->statusLabel();
        $user->forceFill(['deactivated_at' => null, 'suspended_at' => null, 'status_reason' => null])->save();
        AuditLog::record('user.reactivated', 'Reactivated account '.$user->email.($reason ? ': '.$reason : ''), subject: $user,
            old: ['status' => $before], new: array_filter(['status' => $user->statusLabel(), 'reason' => $reason]));
        $user->notify(new AccountStatusChanged(AccountStatusChanged::REACTIVATED, $reason));

        return back()->with('success', $user->name.' can sign in again.');
    }

    /** The same single-use link as "Forgot password", so the administrator never sees or chooses the password. */
    public function sendPasswordReset(User $user): RedirectResponse
    {
        if (! $user->isActive()) {
            return back()->with('error', 'Only an active account can be sent a password reset link.');
        }

        Password::sendResetLink(['email' => $user->email]);
        AuditLog::record('user.password_reset_sent', 'Sent a password reset link to '.$user->email, subject: $user);

        return back()->with('success', 'A password reset link has been sent to '.$user->email.'.');
    }

    public function duplicates(Request $request, DuplicateAccounts $duplicates): View
    {
        $view = array_key_exists((string) $request->input('view'), DuplicateAccounts::CLASSIFICATIONS) ? $request->input('view') : DuplicateAccounts::POSSIBLE;
        $pairs = $duplicates->pairs();

        return view('admin.users.duplicates', [
            'tab' => 'duplicates',
            'view' => $view,
            'pairs' => $pairs->where('classification', $view)->values(),
            'classificationCounts' => $pairs->countBy('classification'),
            'invitationFindings' => $view === DuplicateAccounts::POSSIBLE ? $duplicates->invitationFindings() : collect(),
        ] + $this->summary->build($pairs));
    }

    /** Both accounts side by side: details, what each holds, and their recent history. */
    public function compare(User $first, User $second, DuplicateAccounts $duplicates): View
    {
        abort_if($first->is($second), 404);
        [$first, $second] = $first->id < $second->id ? [$first, $second] : [$second, $first];

        return view('admin.users.compare', [
            'first' => $first,
            'second' => $second,
            'accounts' => collect([$first, $second])->map(fn (User $user) => [
                'user' => $user->load('chapter', 'inviter'),
                'footprint' => AccountFootprint::for($user),
                'lastSignIn' => AccountFootprint::lastSignIn($user),
                'history' => $this->historyOf($user, 8),
            ]),
            'finding' => $duplicates->findPair($first, $second),
        ]);
    }

    /**
     * Records the administrator's decision on a pair. Confirming a duplicate can deactivate the extra account in the
     * same step (with a reason); nothing is merged or deleted, so both accounts keep their history.
     */
    public function review(Request $request, User $first, User $second): RedirectResponse
    {
        abort_if($first->is($second), 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(array_keys(DuplicateReview::DECISIONS))],
            'note' => ['required', 'string', 'min:5', 'max:1000'],
            'deactivate_id' => ['nullable', 'integer', Rule::in([$first->id, $second->id]), Rule::prohibitedIf($request->input('decision') !== DuplicateReview::CONFIRMED)],
        ], [
            'note.required' => 'Explain how you checked: who you asked, what you compared.',
            'deactivate_id.prohibited' => 'Only a confirmed duplicate can be deactivated here.',
        ]);

        $extra = ($data['deactivate_id'] ?? null) ? ($first->id === (int) $data['deactivate_id'] ? $first : $second) : null;
        if ($extra) {
            $this->assertCanBlock($request, $extra, 'deactivate');
        }

        [$low, $high] = DuplicateReview::pairKey($first->id, $second->id);
        $review = DuplicateReview::updateOrCreate(
            ['user_id' => $low, 'other_user_id' => $high],
            ['decision' => $data['decision'], 'note' => $data['note'], 'reviewed_by' => $request->user()->id],
        );
        $decision = DuplicateReview::DECISIONS[$review->decision];
        AuditLog::record('user.duplicate_reviewed', 'Marked accounts #'.$low.' and #'.$high.' as '.strtolower($decision).': '.$data['note'],
            subject: $first, new: ['accounts' => '#'.$low.' and #'.$high, 'decision' => $decision, 'note' => $data['note']]);

        $message = 'Recorded: '.strtolower($decision).'.';
        if ($extra) {
            $keep = $extra->is($first) ? $second : $first;
            if (! $extra->isDeactivated()) {
                $this->deactivateAccount($extra, 'Duplicate of account #'.$keep->id.' ('.$keep->email.'): '.$data['note']);
            }
            $message .= ' Account #'.$extra->id.' ('.$extra->email.') is deactivated; its history is kept.';
        }

        return redirect()->route('admin.users.duplicates', $review->decision === DuplicateReview::CONFIRMED ? ['view' => DuplicateReview::CONFIRMED] : [])
            ->with('success', $message);
    }

    /**
     * Search, filters and paging shared by the All users and Deactivated tabs.
     *
     * @param  Builder<User>  $query
     */
    private function filtered(Request $request, Builder $query, bool $allowStatus): LengthAwarePaginator
    {
        $term = trim((string) $request->input('q'));
        $status = $allowStatus && in_array($request->input('status'), self::LISTED_STATUSES, true) ? $request->input('status') : null;

        return $query->with('chapter')
            ->when(array_key_exists((string) $request->input('role'), User::ROLES), fn ($q) => $q->where('role', $request->input('role')))
            ->when($request->integer('chapter') > 0, fn ($q) => $q->where('chapter_id', $request->integer('chapter')))
            ->when($status, fn ($q) => $q->withStatus($status))
            ->when($term !== '', function ($q) use ($term) {
                $id = ctype_digit(ltrim($term, '#')) ? (int) ltrim($term, '#') : null;
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], User::normalizeEmail($term)).'%';
                $q->where(fn ($w) => $w->matchingName($term)
                    ->orWhere('email', 'like', $like)
                    ->when($id, fn ($w) => $w->orWhere('id', $id)));
            })
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->paginate(20)
            ->withQueryString();
    }

    private function deactivateAccount(User $user, string $reason): void
    {
        $before = $user->statusLabel();
        $user->forceFill(['deactivated_at' => now(), 'status_reason' => $reason, 'remember_token' => Str::random(60)])->save();
        $user->tokens()->delete();
        AuditLog::record('user.deactivated', 'Deactivated account '.$user->email.': '.$reason, subject: $user,
            old: ['status' => $before], new: ['status' => 'Deactivated', 'reason' => $reason]);
        $user->notify(new AccountStatusChanged(AccountStatusChanged::DEACTIVATED, $reason));
    }

    /** Nobody suspends or deactivates themselves, and the last active administrator is never locked out. */
    private function assertCanBlock(Request $request, User $user, string $verb): void
    {
        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['reason' => 'You cannot '.$verb.' your own account.']);
        }
        if ($user->isAdmin()) {
            $this->assertNotLastAdministrator($user, $verb);
        }
    }

    private function assertNotLastAdministrator(User $user, string $verb): void
    {
        if (! User::active()->where('role', User::ROLE_ADMIN)->whereKeyNot($user->id)->exists()) {
            throw ValidationException::withMessages(['role' => 'You cannot '.$verb.' the last active administrator.']);
        }
    }

    /**
     * What happened to an account and what it did, newest first.
     *
     * @return Collection<int, AuditLog>
     */
    private function historyOf(User $user, int $limit = 15): Collection
    {
        return AuditLog::with('user')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('subject_type', 'User')->where('subject_id', $user->id))
                ->orWhere('user_id', $user->id))
            ->latest('id')->limit($limit)->get();
    }

    /**
     * The access an account has, in words, for the audit trail.
     *
     * @return array{role: string, chapter: string}
     */
    private function accessSnapshot(User $user): array
    {
        return ['role' => $user->roleLabel(), 'chapter' => $user->chapter?->name ?? 'No chapter'];
    }

    /**
     * Validation for the parts of an account an administrator controls.
     *
     * @return array<string, array<int, mixed>>
     */
    private function accessRules(Request $request, ?User $user = null): array
    {
        return [
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
            // Only Regional Chapter Managers and Venue Gate Staff work within a chapter: for other roles the field is ignored.
            'chapter_id' => [
                Rule::excludeIf(! in_array($request->input('role'), User::CHAPTER_ROLES, true)),
                'required',
                'integer',
                // Inactive and archived chapters take on no new accounts; someone already there may stay.
                Rule::exists('chapters', 'id')->where(fn ($q) => $q->where('status', Chapter::ACTIVE)
                    ->when($user?->chapter_id, fn ($q) => $q->orWhere('id', $user->chapter_id))),
            ],
        ];
    }

    /** @return array<string, string> */
    private function accessMessages(): array
    {
        return [
            'chapter_id.required' => 'Choose the chapter this account manages or scans for.',
            'chapter_id.exists' => 'Choose an active chapter. Inactive and archived chapters take on no new accounts.',
        ];
    }

    /**
     * Chapters an account can be assigned to: active ones, plus the one it is already in.
     *
     * @return Collection<int, Chapter>
     */
    private function assignableChapters(?User $user = null): Collection
    {
        return Chapter::query()
            ->where(fn ($q) => $q->where('status', Chapter::ACTIVE)->when($user?->chapter_id, fn ($q) => $q->orWhere('id', $user->chapter_id)))
            ->orderBy('name')
            ->get();
    }
}
