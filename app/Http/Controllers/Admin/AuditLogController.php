<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The audit trail, for Global Event Administrators only (enforced by the "role:admin" route group):
 * headline counts, a filterable and searchable list, the full detail of one entry and a CSV export.
 * Read-only: nothing here changes or removes an entry.
 */
class AuditLogController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request): View
    {
        [$filters, $ignored] = $this->filters($request);
        $query = $this->filtered($filters);

        return view('admin.audit-log', [
            'logs' => (clone $query)->with('user')->latest('id')->paginate(self::PER_PAGE)->withQueryString(),
            'stats' => $this->stats(clone $query),
            'filters' => $filters,
            'ignored' => $ignored,
            'users' => User::whereIn('id', AuditLog::query()->select('user_id')->whereNotNull('user_id')->distinct())
                ->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name']),
            'actions' => $this->actionOptions(),
            'retentionDays' => (int) config('audit.retention_days'),
        ]);
    }

    /** One entry in full. Fetched into the details dialog, or shown as its own page without JavaScript. */
    public function show(Request $request, AuditLog $auditLog): View
    {
        $auditLog->load('user');

        return view($request->ajax() ? 'admin.audit-log-detail' : 'admin.audit-log-show', ['log' => $auditLog]);
    }

    /** Every entry the current filters match, as CSV. The export is itself recorded. */
    public function export(Request $request): StreamedResponse
    {
        [$filters] = $this->filters($request);
        $query = $this->filtered($filters)->with('user');
        $count = (clone $query)->count();

        AuditLog::record('audit.exported', 'Exported '.number_format($count).' audit '.Str::plural('entry', $count).' as CSV'.$this->describe($filters));

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID', 'Date and time ('.config('app.timezone').')', 'User', 'Email', 'Role', 'Action', 'Action code', 'Module', 'Description', 'Status', 'Affected record', 'Previous values', 'New values', 'IP address', 'Browser']);

            $query->lazyByIdDesc(500)->each(function (AuditLog $log) use ($out) {
                fputcsv($out, array_map(fn ($cell) => $this->safeCell($cell), [
                    $log->id,
                    $log->created_at?->format('Y-m-d H:i:s'),
                    $log->user?->name ?? 'Guest',
                    $log->user?->email,
                    $log->roleLabel(),
                    $log->actionLabel(),
                    $log->action,
                    $log->moduleLabel(),
                    $log->description,
                    $log->statusLabel(),
                    $log->subjectSummary(),
                    $log->old_values ? json_encode($log->old_values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                    $log->new_values ? json_encode($log->new_values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                    $log->ip_address,
                    $log->browserSummary(),
                ]));
            });

            fclose($out);
        }, 'audit-log-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The filters in the query string. Values that do not make sense are dropped (and named, so the page can say so)
     * rather than failing the whole page.
     *
     * @return array{0: array{q: string, from: ?string, to: ?string, user: ?int, role: ?string, module: ?string, action: ?string, status: ?string, security: bool}, 1: list<string>}
     */
    private function filters(Request $request): array
    {
        $rules = [
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'user' => ['nullable', 'integer', 'min:1'],
            'role' => ['nullable', Rule::in([...array_keys(User::ROLES), 'guest'])],
            'module' => ['nullable', Rule::in(array_keys(AuditLog::MODULES))],
            'action' => ['nullable', 'string', 'max:60', 'regex:/^[a-z_]+\.[a-z_]+$/'],
            'status' => ['nullable', Rule::in(array_keys(AuditLog::STATUSES))],
            'security' => ['nullable', 'in:1'],
        ];
        $validator = Validator::make($request->only(array_keys($rules)), $rules);
        $valid = $validator->valid();
        $ignored = array_keys($validator->invalid());

        $from = $valid['from'] ?? null;
        $to = $valid['to'] ?? null;
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        return [[
            'q' => trim((string) ($valid['q'] ?? '')),
            'from' => $from,
            'to' => $to,
            'user' => isset($valid['user']) ? (int) $valid['user'] : null,
            'role' => $valid['role'] ?? null,
            'module' => $valid['module'] ?? null,
            'action' => $valid['action'] ?? null,
            'status' => $valid['status'] ?? null,
            'security' => ($valid['security'] ?? null) === '1',
        ], $ignored];
    }

    /** @param  array<string, mixed>  $filters */
    private function filtered(array $filters): Builder
    {
        $timezone = config('app.timezone');

        return AuditLog::query()
            ->when($filters['from'], fn (Builder $q, string $from) => $q->where('created_at', '>=', CarbonImmutable::parse($from, $timezone)->startOfDay()))
            ->when($filters['to'], fn (Builder $q, string $to) => $q->where('created_at', '<=', CarbonImmutable::parse($to, $timezone)->endOfDay()))
            ->when($filters['user'], fn (Builder $q, int $user) => $q->where('user_id', $user))
            ->when($filters['role'] === 'guest', fn (Builder $q) => $q->whereNull('user_role'))
            ->when($filters['role'] && $filters['role'] !== 'guest', fn (Builder $q) => $q->where('user_role', $filters['role']))
            ->when($filters['module'], fn (Builder $q, string $module) => $q->where('module', $module))
            ->when($filters['action'], fn (Builder $q, string $action) => $q->where('action', $action))
            ->when($filters['status'], fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['security'], fn (Builder $q) => $q->security())
            ->when($filters['q'] !== '', function (Builder $q) use ($filters) {
                $term = $filters['q'];
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
                // "failed sign-in" finds auth.login_failed: action names are searched by their readable label too.
                $actions = collect(AuditLog::ACTIONS)->filter(fn (string $label) => Str::contains($label, $term, true))->keys()->all();

                $q->where(fn (Builder $w) => $w
                    ->where('description', 'like', $like)
                    ->orWhere('action', 'like', $like)
                    ->orWhereIn('action', $actions)
                    ->orWhere('subject_label', 'like', $like)
                    ->orWhere('ip_address', 'like', $like)
                    ->orWhereHas('user', fn (Builder $u) => $u->matchingName($term)->orWhere('email', 'like', $like)));
            });
    }

    /**
     * The four headline counts, for whatever the filters match.
     *
     * @return array<string, int>
     */
    private function stats(Builder $query): array
    {
        $row = $query->toBase()->selectRaw(
            "count(*) as total,
             sum(case when status = 'success' then 1 else 0 end) as successful,
             sum(case when status = 'failed' then 1 else 0 end) as failed,
             sum(case when status = 'denied' then 1 else 0 end) as denied,
             sum(case when module = 'auth' and status = 'failed' then 1 else 0 end) as failed_sign_ins,
             count(distinct module) as modules"
        )->first();

        return [
            'total' => (int) $row->total,
            'successful' => (int) $row->successful,
            'failed' => (int) $row->failed,
            'denied' => (int) $row->denied,
            'unsuccessful' => (int) $row->failed + (int) $row->denied,
            'failed_sign_ins' => (int) $row->failed_sign_ins,
            'security' => (int) $row->failed_sign_ins + (int) $row->denied,
            'modules' => (int) $row->modules,
        ];
    }

    /**
     * Actions to filter by, grouped by module: the ones the application records plus any others already in the log.
     *
     * @return Collection<string, array<string, string>>
     */
    private function actionOptions(): Collection
    {
        $known = AuditLog::query()->select('action')->distinct()->pluck('action');

        return collect(AuditLog::ACTIONS)->keys()->merge($known)->unique()
            ->groupBy(fn (string $action) => AuditLog::PREFIX_MODULES[Str::before($action, '.')] ?? 'system')
            ->sortBy(fn ($actions, string $module) => array_search($module, array_keys(AuditLog::MODULES), true))
            ->mapWithKeys(fn (Collection $actions, string $module) => [
                AuditLog::MODULES[$module] ?? Str::headline($module) => $actions
                    ->mapWithKeys(fn (string $action) => [$action => AuditLog::ACTIONS[$action] ?? Str::headline(Str::after($action, '.'))])
                    ->sort()
                    ->all(),
            ]);
    }

    /** @param  array<string, mixed>  $filters */
    private function describe(array $filters): string
    {
        $parts = collect([
            'search "'.$filters['q'].'"' => $filters['q'] !== '',
            'from '.$filters['from'] => (bool) $filters['from'],
            'to '.$filters['to'] => (bool) $filters['to'],
            'user #'.$filters['user'] => (bool) $filters['user'],
            'role '.$filters['role'] => (bool) $filters['role'],
            'module '.$filters['module'] => (bool) $filters['module'],
            'action '.$filters['action'] => (bool) $filters['action'],
            'status '.$filters['status'] => (bool) $filters['status'],
            'security events only' => $filters['security'],
        ])->filter()->keys();

        return $parts->isEmpty() ? ' (no filters)' : ' ('.$parts->implode(', ').')';
    }

    /** Stops a spreadsheet from running a cell as a formula (CSV injection). */
    private function safeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
