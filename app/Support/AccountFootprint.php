<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Everything that refers to an account: what would be at stake if it were ever merged or removed. Shown when an
 * administrator reviews an account or compares two possible duplicates, so a decision is taken knowing what each
 * account holds. Reading only; accounts are never deleted.
 */
class AccountFootprint
{
    /**
     * Counts per kind of record, in a fixed order.
     *
     * @return array<string, int>
     */
    public static function for(User $user): array
    {
        $registrations = DB::table('registrations')->where('user_id', $user->id);

        return [
            'Event registrations' => (clone $registrations)->count(),
            'Tickets issued' => (clone $registrations)->where('status', Registration::CONFIRMED)->count(),
            'Events attended' => (clone $registrations)->whereNotNull('checked_in_at')->count(),
            'Payments' => (clone $registrations)->whereIn('payment_status', [Registration::PAYMENT_VERIFIED, Registration::PAYMENT_REFUNDED])->count(),
            'Refund requests' => (clone $registrations)->whereNotNull('refund_status')->count(),
            'Speaker assignments' => DB::table('event_speaker')->where('user_id', $user->id)->count(),
            'Speaker proposals' => DB::table('speaker_proposals')->where('user_id', $user->id)->count(),
            'Materials uploaded' => DB::table('materials')->where('uploaded_by', $user->id)->count(),
            'Gate assignments' => DB::table('event_staff')->where('user_id', $user->id)->count(),
            'Tickets scanned' => DB::table('check_ins')->where('scanned_by', $user->id)->count(),
            'Events created' => DB::table('events')->where('created_by', $user->id)->count(),
            'Notifications' => DB::table('notifications')->where('notifiable_type', User::class)->where('notifiable_id', $user->id)->count(),
            'Audit entries' => AuditLog::where('user_id', $user->id)
                ->orWhere(fn ($q) => $q->where('subject_type', 'User')->where('subject_id', $user->id))->count(),
        ];
    }

    /** When the account last signed in, from the audit log. */
    public static function lastSignIn(User $user): ?string
    {
        return AuditLog::where('user_id', $user->id)->where('action', 'auth.login')->latest('id')->value('created_at');
    }
}
