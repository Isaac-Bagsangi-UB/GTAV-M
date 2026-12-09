<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Models\RegistrationCorrection;

/**
 * An organiser or administrator corrected the attendee's payment record or attendance. The attendee sees what
 * changed; the internal reason stays with the staff record.
 */
class RegistrationRecordCorrected extends SignalNotification
{
    protected string $category = 'tickets';

    public function __construct(public Registration $registration, public RegistrationCorrection $correction) {}

    public function signal(object $notifiable): array
    {
        $attendance = $this->correction->kind === RegistrationCorrection::ATTENDANCE;
        $attended = $this->registration->checked_in_at !== null;

        return $this->forRegistration($this->registration) + [
            'kind' => 'announcement',
            'title' => $attendance
                ? ($attended ? 'Your attendance was recorded' : 'Your attendance record was corrected')
                : 'Your payment record was corrected',
            'body' => implode('. ', $this->correction->changes()).'.',
            'action' => $attendance && $attended
                ? ['url' => route('attendee.certificates'), 'label' => 'My certificates']
                : ['url' => route('registrations.index'), 'label' => 'See my registrations'],
        ];
    }

    public function dedupeKey(): ?string
    {
        return 'correction:'.$this->correction->id;
    }
}
