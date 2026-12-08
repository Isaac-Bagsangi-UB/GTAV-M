<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Administrators manage access, not people's personal details:
 * they create accounts, assign roles and chapters, send password reset links and deactivate or reactivate accounts.
 * Names, contact details and passwords belong to the account holder, who changes them from their own profile.
 * Accounts are never deleted, so registrations, certificates and the audit trail stay intact.
 */
class UserController extends Controller
{
    /**
     * The account statuses the list can be filtered by.
     *
     * @var array<string, string>
     */
    public const STATUSES = ['active' => 'Active', 'deactivated' => 'Deactivated'];

    public function index(Request $request): View
    {
        $status = array_key_exists($request->input('status'), self::STATUSES) ? $request->input('status') : null;

        $users = User::with('chapter')
            ->when(
                $request->filled('role') && array_key_exists($request->input('role'), User::ROLES),
                fn ($q) => $q->where('role', $request->input('role'))
            )
            ->when($status === 'active', fn ($q) => $q->whereNull('deactivated_at'))
            ->when($status === 'deactivated', fn ($q) => $q->whereNotNull('deactivated_at'))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->input('q').'%';
                $q->where(fn ($w) => $w->matchingName($request->string('q')->toString())
                    ->orWhere('email', 'like', $term)
                    ->orWhere('company', 'like', $term));
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->paginate(20)
            ->withQueryString();

        return view('admin.users.index', ['users' => $users, 'statuses' => self::STATUSES]);
    }

    public function create(): View
    {
        return view('admin.users.form', [
            'user' => new User(['role' => User::ROLE_MANAGER]),
            'chapters' => $this->assignableChapters(),
        ]);
    }

    /** New accounts get no password from the administrator: the person sets their own from an emailed link. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            ...$this->accessRules($request),
        ], $this->accessMessages());

        $user = User::create($this->withChapterRule($data) + ['password' => Str::random(40)]);
        Password::sendResetLink(['email' => $user->email]);
        AuditLog::record('user.created', 'Created account '.$user->email.' with role '.$user->roleLabel(), subject: $user, new: $this->accessSnapshot($user));

        return redirect()->route('admin.users.index')
            ->with('success', 'Account created. '.$user->first_name.' has been emailed a link to set a password.');
    }

    public function edit(User $user): View
    {
        return view('admin.users.form', [
            'user' => $user,
            'chapters' => $this->assignableChapters($user),
        ]);
    }

    /** Only the role and chapter can be changed here; everything else is the account holder's. */
    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $this->withChapterRule($request->validate($this->accessRules($request, $user), $this->accessMessages()));

        if ($user->is($request->user()) && $data['role'] !== User::ROLE_ADMIN) {
            return back()->withInput()->with('error', 'You cannot remove your own administrator role.');
        }

        $oldRole = $user->roleLabel();
        $before = $this->accessSnapshot($user);
        $user->update($data);
        $after = $this->accessSnapshot($user->load('chapter'));
        $changed = array_keys(array_diff_assoc($after, $before));
        AuditLog::record(
            'user.updated',
            'Updated access for '.$user->email.($oldRole !== $user->roleLabel() ? ': role changed from '.$oldRole.' to '.$user->roleLabel() : ''),
            subject: $user,
            old: array_intersect_key($before, array_flip($changed)),
            new: array_intersect_key($after, array_flip($changed)),
        );

        return redirect()->route('admin.users.index')->with('success', 'Access updated.');
    }

    /** Signs the person out everywhere and stops them signing in again, keeping everything they did. */
    public function deactivate(Request $request, User $user): RedirectResponse
    {
        if ($user->is($request->user())) {
            return back()->with('error', 'You cannot deactivate your own account.');
        }

        if ($user->isActive()) {
            $user->forceFill(['deactivated_at' => now(), 'remember_token' => Str::random(60)])->save();
            $user->tokens()->delete();
            AuditLog::record('user.deactivated', 'Deactivated account '.$user->email, subject: $user, old: ['status' => 'Active'], new: ['status' => 'Deactivated']);
        }

        return back()->with('success', $user->name.' has been deactivated and can no longer sign in.');
    }

    public function reactivate(User $user): RedirectResponse
    {
        if (! $user->isActive()) {
            $user->forceFill(['deactivated_at' => null])->save();
            AuditLog::record('user.reactivated', 'Reactivated account '.$user->email, subject: $user, old: ['status' => 'Deactivated'], new: ['status' => 'Active']);
        }

        return back()->with('success', $user->name.' can sign in again.');
    }

    /** The same single-use link as "Forgot password", so the administrator never sees or chooses the password. */
    public function sendPasswordReset(User $user): RedirectResponse
    {
        if (! $user->isActive()) {
            return back()->with('error', 'Reactivate the account before sending a password reset link.');
        }

        Password::sendResetLink(['email' => $user->email]);
        AuditLog::record('user.password_reset_sent', 'Sent a password reset link to '.$user->email, subject: $user);

        return back()->with('success', 'A password reset link has been sent to '.$user->email.'.');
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
            'chapter_id' => [
                Rule::requiredIf(in_array($request->input('role'), User::CHAPTER_ROLES, true)),
                'nullable', 'integer',
                // Inactive and archived chapters take on no new accounts; someone already there may stay.
                Rule::exists('chapters', 'id')->where(fn ($q) => $q->where('status', Chapter::ACTIVE)
                    ->when($user?->chapter_id, fn ($q) => $q->orWhere('id', $user->chapter_id))),
            ],
        ];
    }

    /** @return array<string, string> */
    private function accessMessages(): array
    {
        return ['chapter_id.exists' => 'Choose an active chapter. Inactive and archived chapters take on no new accounts.'];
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

    /**
     * Only chapter-scoped roles keep a chapter.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withChapterRule(array $data): array
    {
        if (! in_array($data['role'], User::CHAPTER_ROLES, true)) {
            $data['chapter_id'] = null;
        }

        return $data;
    }
}
