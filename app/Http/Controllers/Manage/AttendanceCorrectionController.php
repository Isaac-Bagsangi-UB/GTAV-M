<?php

namespace App\Http\Controllers\Manage;

use App\Exceptions\RegistrationException;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Registration;
use App\Services\CheckInService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * An event's managers (and administrators) correct its attendance by hand: a missed scan is recorded, or an
 * admission recorded by mistake is removed. The gate scans stay as they were; each correction keeps the value before
 * it, the reason and who made it.
 */
class AttendanceCorrectionController extends Controller
{
    public function store(Request $request, Event $event, Registration $registration, CheckInService $checkIns): RedirectResponse
    {
        Gate::authorize('correct-attendance', $event);

        $data = $request->validate([
            'attended' => ['required', 'boolean'],
            'attended_at' => ['exclude_unless:attended,1', 'required', 'date_format:Y-m-d\TH:i'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'attended_at.required' => 'Give the time the person arrived.',
            'reason.required' => 'Say why the attendance is being corrected; it is kept with the record.',
        ]);

        $attendedAt = isset($data['attended_at']) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['attended_at']) : null;

        try {
            $checkIns->correctAttendance($registration, $request->user(), $attendedAt, $data['reason']);
        } catch (RegistrationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $attendedAt
            ? $registration->user->name.' is now recorded as attended. The correction is kept with the ticket.'
            : $registration->user->name.'\'s admission was removed. The original scan and the correction are kept.');
    }
}
