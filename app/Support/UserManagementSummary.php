<?php

namespace App\Support;

use App\Models\AccountInvitation;
use App\Models\Chapter;
use App\Models\User;
use Illuminate\Support\Collection;

/** The summary cards, tab counts and chapter list every User Management tab shows, read from the database. */
class UserManagementSummary
{
    public function __construct(private DuplicateAccounts $duplicates) {}

    /**
     * @param  Collection<int, array<string, mixed>>|null  $pairs  the duplicate findings, when the caller has them already
     * @return array{summary: array<string, int>, tabCounts: array<string, int>, chapters: Collection<int, Chapter>}
     */
    public function build(?Collection $pairs = null): array
    {
        $pendingInvitations = AccountInvitation::currentlyIn(AccountInvitation::PENDING)->count();

        return [
            'summary' => [
                'Total users' => User::count(),
                'Active users' => User::active()->count(),
                'Pending invitations' => $pendingInvitations,
                'Suspended accounts' => User::withStatus(User::STATUS_SUSPENDED)->count(),
            ],
            'tabCounts' => [
                'users' => User::whereNull('deactivated_at')->count(),
                'invitations' => $pendingInvitations,
                'duplicates' => ($pairs ?? $this->duplicates->pairs())->where('classification', DuplicateAccounts::POSSIBLE)->count(),
                'deactivated' => User::whereNotNull('deactivated_at')->count(),
            ],
            'chapters' => Chapter::orderBy('name')->get(['id', 'name', 'code']),
        ];
    }
}
