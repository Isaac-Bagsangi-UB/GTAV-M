<?php

namespace App\Support;

use App\Models\AccountInvitation;
use App\Models\DuplicateReview;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Finds accounts that may belong to the same person, for an administrator to review. It only flags: nothing here
 * merges, deactivates or deletes anything.
 *
 * Identity rules:
 *  - The same email address (ignoring letter case and spaces) is a strong sign on its own.
 *  - A matching or near-identical name is never enough by itself (many people share a name). It flags a pair only
 *    together with other matching details: the same company, the same phone number, a near-identical email address
 *    (same mailbox at another domain, or one or two characters apart at the same domain) or conflicting chapter
 *    assignments.
 *  - Role, chapter and status describe a finding (shown as context) but never establish one.
 *
 * Each flagged pair shows its reasons. An administrator's decision (confirmed / not a duplicate) is stored in
 * duplicate_reviews, and a pair marked "not a duplicate" is not flagged again.
 */
class DuplicateAccounts
{
    public const POSSIBLE = 'possible';

    public const CLASSIFICATIONS = [
        self::POSSIBLE => 'Possible duplicate',
        DuplicateReview::CONFIRMED => 'Confirmed duplicate',
        DuplicateReview::SEPARATE => 'Not a duplicate',
    ];

    /**
     * Every flagged pair, with its reasons and the administrator's decision, if any.
     *
     * @return Collection<int, array{key: string, first: User, second: User, reasons: list<string>, context: list<string>, strong: bool, classification: string, review: ?DuplicateReview}>
     */
    public function pairs(): Collection
    {
        $users = User::with('chapter')->orderBy('id')->get([
            'id', 'first_name', 'last_name', 'email', 'role', 'chapter_id', 'company', 'phone',
            'deactivated_at', 'suspended_at', 'invited_at', 'email_verified_at', 'created_at',
        ]);
        $reviews = DuplicateReview::with('reviewer')->get()->keyBy(fn (DuplicateReview $review) => $review->user_id.'-'.$review->other_user_id);

        $pairs = collect();
        foreach ($this->candidatePairs($users) as [$first, $second]) {
            $finding = $this->compare($first, $second);
            $review = $reviews->get($first->id.'-'.$second->id);
            if ($finding === null && $review === null) {
                continue;
            }
            $pairs->push([
                'key' => $first->id.'-'.$second->id,
                'first' => $first,
                'second' => $second,
                'reasons' => $finding['reasons'] ?? ['No longer matches the duplicate rules'],
                'context' => $this->context($first, $second),
                'strong' => $finding['strong'] ?? false,
                'classification' => $review?->decision ?? self::POSSIBLE,
                'review' => $review,
            ]);
        }

        // Reviewed pairs that the rules no longer pick up (a name was corrected, say) still belong in the history.
        $byId = $users->keyBy('id');
        foreach ($reviews as $key => $review) {
            if ($pairs->contains('key', $key) || ! $byId->has($review->user_id) || ! $byId->has($review->other_user_id)) {
                continue;
            }
            $first = $byId[$review->user_id];
            $second = $byId[$review->other_user_id];
            $pairs->push(['key' => $key, 'first' => $first, 'second' => $second, 'reasons' => ['No longer matches the duplicate rules'],
                'context' => $this->context($first, $second), 'strong' => false, 'classification' => $review->decision, 'review' => $review]);
        }

        return $pairs->sortByDesc(fn (array $pair) => [$pair['strong'], max($pair['first']->id, $pair['second']->id)])->values();
    }

    /** The finding for one pair, or null when the two accounts are not flagged. */
    public function findPair(User $first, User $second): ?array
    {
        [$low, $high] = DuplicateReview::pairKey($first->id, $second->id);

        return $this->pairs()->firstWhere('key', $low.'-'.$high);
    }

    /**
     * Problems with invitations: an address invited again and again, an invitation to an address that already has an
     * account, and a pending invitation whose person looks like an existing account under another address.
     *
     * @return Collection<int, array{invitation: AccountInvitation, reasons: list<string>, account: ?User}>
     */
    public function invitationFindings(): Collection
    {
        $invitations = AccountInvitation::with('chapter')->latest('id')->get();
        $countsByEmail = $invitations->countBy('email');
        $users = User::with('chapter')->get(['id', 'first_name', 'last_name', 'email', 'role', 'chapter_id', 'company', 'phone', 'deactivated_at', 'suspended_at', 'invited_at', 'email_verified_at']);
        $usersByEmail = $users->keyBy('email');

        // An invitation that belongs to an old-style pending account is checked through that account's pairs instead.
        return $invitations->unique('email')->filter(fn (AccountInvitation $invitation) => $invitation->canBeResent() && $invitation->user_id === null)
            ->map(function (AccountInvitation $invitation) use ($countsByEmail, $usersByEmail, $users) {
                $reasons = [];
                $account = null;
                if (($countsByEmail[$invitation->email] ?? 0) > 1) {
                    $reasons[] = 'This address has been invited '.$countsByEmail[$invitation->email].' times';
                }
                $sameAddress = $usersByEmail->get($invitation->email);
                if ($sameAddress && $sameAddress->id !== $invitation->user_id) {
                    $reasons[] = 'An account with this address already exists';
                    $account = $sameAddress;
                }
                foreach ($users as $user) {
                    if ($user->id === $invitation->user_id || $user->email === $invitation->email) {
                        continue;
                    }
                    if ($this->namesMatch($invitation->first_name, $invitation->last_name, $user->first_name, $user->last_name)
                        && ($reason = $this->similarEmailReason($invitation->email, $user->email))) {
                        $reasons[] = 'Same name as account #'.$user->id.' ('.$user->email.'), and '.lcfirst($reason);
                        $account ??= $user;
                    }
                }

                return $reasons === [] ? null : ['invitation' => $invitation, 'reasons' => $reasons, 'account' => $account];
            })->filter()->values();
    }

    /**
     * Pairs that share an email address or a name part (first or last, either way round): the only pairs that can possibly match,
     * so the whole user table is never compared with itself.
     *
     * @param  Collection<int, User>  $users
     * @return list<array{0: User, 1: User}>
     */
    private function candidatePairs(Collection $users): array
    {
        $blocks = [];
        foreach ($users as $user) {
            $blocks['email:'.User::normalizeEmail($user->email)][] = $user;
            // Either name part, so a first and last name entered the other way round still meet.
            foreach (array_unique([$this->normalizeName($user->first_name), $this->normalizeName($user->last_name)]) as $part) {
                if ($part !== '') {
                    $blocks['name:'.$part][] = $user;
                }
            }
        }

        $pairs = [];
        foreach ($blocks as $members) {
            $count = count($members);
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $pairs[$members[$i]->id.'-'.$members[$j]->id] = [$members[$i], $members[$j]];
                }
            }
        }

        return array_values($pairs);
    }

    /** @return array{reasons: list<string>, strong: bool}|null */
    private function compare(User $first, User $second): ?array
    {
        if (User::normalizeEmail($first->email) === User::normalizeEmail($second->email)) {
            return ['reasons' => ['The same email address, written differently ('.$first->email.' and '.$second->email.')'], 'strong' => true];
        }

        if (! $this->namesMatch($first->first_name, $first->last_name, $second->first_name, $second->last_name)) {
            return null;
        }

        $supporting = [];
        if (($company = $this->normalizeName((string) $first->company)) !== '' && $company === $this->normalizeName((string) $second->company)) {
            $supporting[] = 'The same company ('.$first->company.')';
        }
        $phone = preg_replace('/\D+/', '', (string) $first->phone);
        if (strlen($phone) >= 7 && $phone === preg_replace('/\D+/', '', (string) $second->phone)) {
            $supporting[] = 'The same phone number';
        }
        if ($reason = $this->similarEmailReason($first->email, $second->email)) {
            $supporting[] = $reason;
        }
        if ($first->hasRole(...User::CHAPTER_ROLES) && $second->hasRole(...User::CHAPTER_ROLES)
            && $first->chapter_id && $second->chapter_id && $first->chapter_id !== $second->chapter_id) {
            $supporting[] = 'Conflicting chapter assignments ('.$first->chapter?->name.' and '.$second->chapter?->name.')';
        }

        if ($supporting === []) {
            return null;
        }

        $name = $this->normalizeName($first->name) === $this->normalizeName($second->name) ? 'The same name' : 'Nearly the same name';

        return ['reasons' => [$name.' ('.$first->name.' and '.$second->name.')', ...$supporting], 'strong' => false];
    }

    /**
     * Facts that help the review but are not evidence on their own.
     *
     * @return list<string>
     */
    private function context(User $first, User $second): array
    {
        $context = [];
        if ($first->isActive() && $second->isActive()) {
            $context[] = 'Both accounts are active';
        }
        if ($first->role === $second->role) {
            $context[] = 'Both are '.$first->roleLabel();
        }
        if ($first->hasPendingInvitation() || $second->hasPendingInvitation()) {
            $context[] = 'One account has never been set up';
        }

        return $context;
    }

    /** The same name ignoring case, accents and spacing, a first and last name swapped, or one letter off. */
    private function namesMatch(?string $firstA, ?string $lastA, ?string $firstB, ?string $lastB): bool
    {
        $a = [$this->normalizeName($firstA), $this->normalizeName($lastA)];
        $b = [$this->normalizeName($firstB), $this->normalizeName($lastB)];
        if (in_array('', [...$a, ...$b], true)) {
            return false;
        }
        if ($a === $b || $a === array_reverse($b)) {
            return true;
        }

        return levenshtein($a[0].' '.$a[1], $b[0].' '.$b[1]) <= 1;
    }

    private function similarEmailReason(string $first, string $second): ?string
    {
        [$localA, $domainA] = array_pad(explode('@', User::normalizeEmail($first), 2), 2, '');
        [$localB, $domainB] = array_pad(explode('@', User::normalizeEmail($second), 2), 2, '');
        $localA = Str::before($localA, '+');
        $localB = Str::before($localB, '+');

        if ($localA === $localB && $domainA !== $domainB) {
            return 'The same mailbox name at another domain ('.$first.' and '.$second.')';
        }
        if ($domainA === $domainB && $localA !== $localB && levenshtein($localA, $localB) <= 2) {
            return 'Nearly the same email address ('.$first.' and '.$second.')';
        }
        if ($domainA === $domainB && str_replace('.', '', $localA) === str_replace('.', '', $localB)) {
            return 'The same email address apart from dots or a +tag ('.$first.' and '.$second.')';
        }

        return null;
    }

    private function normalizeName(?string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) $name))));
    }
}
