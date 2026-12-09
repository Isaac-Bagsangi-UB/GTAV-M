<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\User;
use App\Notifications\ChapterDetailsChanged;
use App\Services\ChapterGovernance;
use App\Services\ChapterReportService;
use App\Support\Recipients;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Regional chapters, for Global Event Administrators only (route middleware "role:admin").
 *
 * Chapters are never removed while anything depends on them: they are deactivated (no new work) or archived
 * (read-only history) instead. Every change is recorded in the audit log with the values before and after.
 */
class ChapterController extends Controller
{
    public function __construct(private ChapterGovernance $governance) {}

    public function index(Request $request, ChapterReportService $reports): View
    {
        $status = array_key_exists((string) $request->input('status'), Chapter::STATUSES) ? $request->input('status') : null;
        $region = $request->filled('region') ? (string) $request->input('region') : null;
        $term = trim((string) $request->input('q'));

        $rows = $reports->chapters(scope: fn (Builder $q) => $q
            ->when($status, fn (Builder $q) => $q->where('chapters.status', $status))
            ->when($region, fn (Builder $q) => $q->where('chapters.region', $region))
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('chapters.name', 'like', '%'.$term.'%')
                ->orWhere('chapters.code', 'like', '%'.$term.'%')
                ->orWhere('chapters.region', 'like', '%'.$term.'%'))));

        return view('admin.chapters.index', [
            'rows' => $rows,
            'regions' => Chapter::query()->orderBy('region')->distinct()->pluck('region'),
            'statusCounts' => Chapter::query()->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status'),
            'filtered' => $status || $region || $term !== '',
        ]);
    }

    public function show(Chapter $chapter, ChapterReportService $reports): View
    {
        $counts = $this->governance->dependencies($chapter);

        return view('admin.chapters.show', [
            'chapter' => $chapter->load(['statusChanger', 'managers' => fn ($q) => $q->orderBy('first_name')]),
            'row' => $reports->chapters($chapter->id)->first(),
            'counts' => $counts,
            'summary' => $this->governance->summary($counts),
            'actions' => $this->governance->actions($chapter, $counts),
            'events' => $chapter->events()->with('parent')->orderByDesc('starts_at')->limit(8)->get(),
            'history' => AuditLog::query()->with('user')
                ->where('subject_type', 'Chapter')->where('subject_id', $chapter->id)
                ->latest('id')->limit(10)->get(),
            'managerOptions' => $chapter->isActive() ? $this->managerOptions($chapter) : collect(),
        ]);
    }

    public function create(): View
    {
        return view('admin.chapters.form', ['chapter' => new Chapter, 'managerOptions' => $this->managerOptions()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $managerId = $request->validate([
            'manager_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', User::ROLE_MANAGER)->where(fn ($q) => User::constrainToActive($q))],
        ], ['manager_id.exists' => 'Choose an active account with the Chapter Manager role.'])['manager_id'] ?? null;

        $chapter = DB::transaction(function () use ($data, $managerId, $request) {
            $chapter = Chapter::create($data);
            AuditLog::record('chapter.created', 'Created chapter '.$chapter->name.' ('.$chapter->code.')', subject: $chapter, new: $chapter->only(['name', 'code', 'region', 'status']));

            if ($managerId) {
                $this->governance->assignManager($chapter, User::findOrFail($managerId), $request->user());
            }

            return $chapter;
        });
        Notification::send(Recipients::administrators()->reject(fn (User $admin) => $admin->is($request->user())), new ChapterDetailsChanged($chapter, created: true));

        return redirect()->route('admin.chapters.show', $chapter)->with('success', 'Chapter created.');
    }

    public function edit(Chapter $chapter): View|RedirectResponse
    {
        if ($chapter->isArchived()) {
            return redirect()->route('admin.chapters.show', $chapter)->with('error', 'An archived chapter is read-only. Restore it first to change its details.');
        }

        return view('admin.chapters.form', [
            'chapter' => $chapter,
            'impact' => ['events' => $chapter->events()->count(), 'users' => $chapter->users()->count()],
        ]);
    }

    public function update(Request $request, Chapter $chapter): RedirectResponse
    {
        if ($chapter->isArchived()) {
            AuditLog::record('chapter.update_refused', 'Refused to edit archived chapter '.$chapter->name, status: AuditLog::FAILED, subject: $chapter);

            return redirect()->route('admin.chapters.show', $chapter)->with('error', 'An archived chapter is read-only. Restore it first to change its details.');
        }

        // Only the chapter row changes. Events, accounts and registrations point at it by ID, so they follow
        // a new name or code without being touched.
        $chapter->update($this->validated($request, $chapter));
        [$old, $new] = AuditLog::changesOf($chapter);

        if ($new === []) {
            return redirect()->route('admin.chapters.show', $chapter)->with('success', 'Nothing changed.');
        }

        AuditLog::record('chapter.updated', 'Updated chapter '.$chapter->name.' ('.$chapter->code.'): changed '.implode(', ', array_keys($new)), subject: $chapter, old: $old, new: $new);
        Notification::send(Recipients::chapterManagers($chapter->id), new ChapterDetailsChanged($chapter, created: false, fields: array_keys($new)));

        return redirect()->route('admin.chapters.show', $chapter)->with('success', isset($new['code'])
            ? 'Chapter updated. Its events, accounts and reports now show the code '.$chapter->code.'.'
            : 'Chapter updated.');
    }

    public function destroy(Request $request, Chapter $chapter): RedirectResponse
    {
        $blockers = $this->governance->delete($chapter, $request->user());

        if ($blockers !== []) {
            return redirect()->route('admin.chapters.show', $chapter)->with('error', 'This chapter cannot be deleted. '.$blockers[0].' Deactivate or archive it instead: its history is kept and it takes on no new work.');
        }

        return redirect()->route('admin.chapters.index')->with('success', 'Chapter deleted.');
    }

    /** Deactivate, reactivate, archive or restore. The route only accepts those four actions. */
    public function transition(Request $request, Chapter $chapter, string $action): RedirectResponse
    {
        $reason = null;
        if (in_array($action, ChapterGovernance::NEEDS_REASON, true)) {
            $reason = $request->validate([
                'status_reason' => ['required', 'string', 'min:10', 'max:1000'],
            ], [
                'status_reason.required' => 'Give a reason. It is kept with the chapter and in the audit log.',
                'status_reason.min' => 'Give a reason of at least 10 characters, so others understand it later.',
            ])['status_reason'];
        }

        $this->governance->transition($chapter, $action, $request->user(), $reason);

        return redirect()->route('admin.chapters.show', $chapter)->with('success', match ($action) {
            'deactivate' => $chapter->name.' is inactive. Its events and records are unchanged; it takes on no new work.',
            'reactivate' => $chapter->name.' is active again.',
            'archive' => $chapter->name.' is archived and read-only. Its history stays in reports.',
            'restore' => $chapter->name.' is restored as inactive. Reactivate it to start new work.',
        });
    }

    public function storeManager(Request $request, Chapter $chapter): RedirectResponse
    {
        $data = $request->validate(['manager_id' => ['required', 'integer', 'exists:users,id']]);
        $manager = User::findOrFail($data['manager_id']);

        $this->governance->assignManager($chapter, $manager, $request->user());

        return redirect()->route('admin.chapters.show', $chapter)->with('success', $manager->name.' now manages '.$chapter->name.'.');
    }

    /**
     * Accounts with the Chapter Manager role that could manage this chapter, with where they are now.
     *
     * @return Collection<int, User>
     */
    private function managerOptions(?Chapter $chapter = null): Collection
    {
        return User::query()->with('chapter')
            ->where('role', User::ROLE_MANAGER)
            ->active()
            ->when($chapter, fn ($q) => $q->where(fn ($q) => $q->whereNull('chapter_id')->orWhere('chapter_id', '!=', $chapter->id)))
            ->orderBy('first_name')
            ->get();
    }

    /**
     * Name, code and region, checked the same way on create and edit. Names and codes are unique whatever their
     * letter case, so "Apac" cannot sit next to "APAC".
     *
     * @return array{name: string, code: string, region: string}
     */
    private function validated(Request $request, ?Chapter $chapter = null): array
    {
        $request->merge([
            'name' => preg_replace('/\s+/', ' ', trim((string) $request->input('name'))),
            'code' => strtoupper(trim((string) $request->input('code'))),
            'region' => preg_replace('/\s+/', ' ', trim((string) $request->input('region'))),
        ]);

        return $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120', 'regex:/\pL/u',
                function (string $attribute, string $value, Closure $fail) use ($chapter) {
                    $taken = Chapter::query()->whereRaw('lower(name) = ?', [mb_strtolower($value)])
                        ->when($chapter, fn ($q) => $q->whereKeyNot($chapter->id))->exists();
                    if ($taken) {
                        $fail('Another chapter already uses this name.');
                    }
                }],
            'code' => ['required', 'string', 'regex:'.Chapter::CODE_PATTERN, Rule::unique('chapters', 'code')->ignore($chapter?->id)],
            'region' => ['required', 'string', 'min:2', 'max:120', "regex:/^[\pL\pM][\pL\pM\s.,'&()\/-]*$/u"],
        ], [
            'name.regex' => 'The chapter name must contain letters.',
            'code.regex' => 'Use 2 to 8 letters or digits, starting with a letter (for example APAC or NA1).',
            'code.unique' => 'Another chapter already uses this code.',
            'region.regex' => 'Use letters, spaces and simple punctuation for the region, for example "South East Asia".',
        ]);
    }
}
