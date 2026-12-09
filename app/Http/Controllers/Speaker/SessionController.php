<?php

namespace App\Http\Controllers\Speaker;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The guest speaker's certificate of appreciation. */
class SessionController extends Controller
{
    /**
     * PDF certificate, only for a session the speaker confirmed, at an event that took place: it has ended and was
     * not cancelled. Archived events keep their certificates.
     */
    public function certificate(Request $request, Event $event): Response
    {
        $session = $request->user()->sessions()->with('chapter')->whereKey($event->id)->firstOrFail();

        abort_if($session->status === 'cancelled', 403, 'This event was cancelled, so there is no certificate for it.');
        abort_unless($session->ends_at->isPast(), 403, 'Speaker certificates are available after the event ends.');

        AuditLog::record('certificate.downloaded', 'Downloaded the speaker certificate for "'.$session->title.'"', subject: $session);

        return Pdf::loadView('pdf.certificate', [
            'heading' => 'Certificate of Appreciation',
            'person' => $request->user(),
            'event' => $session,
            'lead' => 'served as guest speaker at the '.strtolower($session->typeLabel()),
            'topic' => $session->pivot->topic,
            'number' => 'SPK-'.$session->id.'-'.$request->user()->id,
            'note' => 'Issued to the assigned speaker of this event',
        ])->setPaper('a4', 'landscape')->download('speaker-certificate-'.$session->id.'.pdf');
    }
}
