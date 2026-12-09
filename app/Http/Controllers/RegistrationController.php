<?php

namespace App\Http\Controllers;

use App\Exceptions\RegistrationException;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Registration;
use App\Services\PaymentService;
use App\Services\RegistrationService;
use App\Support\QrCode;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** The attendee's own registrations, entry passes and certificates. */
class RegistrationController extends Controller
{
    /**
     * The groups of passes a visitor can switch between, with their labels.
     *
     * @var array<string, string>
     */
    public const SHOWS = [
        'upcoming' => 'Upcoming',
        'past' => 'Past',
        'cancelled' => 'Cancelled',
        'all' => 'All',
    ];

    /**
     * The attendee's passes, grouped into upcoming, past and cancelled. A search box (event, city, venue or
     * reference) and an event-type filter narrow every group; "show" picks which group is listed.
     */
    public function index(Request $request): View
    {
        $show = array_key_exists((string) $request->query('show'), self::SHOWS) ? (string) $request->query('show') : 'upcoming';
        $type = array_key_exists((string) $request->query('type'), Event::TYPES) ? (string) $request->query('type') : null;
        $search = mb_strtolower(trim((string) $request->query('q')));

        $registrations = $request->user()->registrations()
            ->with(['event' => fn ($q) => $q->with('chapter')->withCount(['publishedMaterials as materials_count'])])
            ->get()
            ->filter(fn (Registration $r) => (! $type || $r->event->type === $type)
                && ($search === '' || str_contains(mb_strtolower(implode(' ', [
                    $r->event->title, $r->event->venue, $r->event->city, $r->reference_code,
                ])), $search)))
            ->sortBy(fn (Registration $r) => $r->event->starts_at)
            ->values();

        // A registration for a cancelled event counts as cancelled, whatever its own status: its ticket is void.
        $active = fn (Registration $r) => in_array($r->status, Registration::HOLDS_SEAT, true) && $r->event->status !== 'cancelled';
        $groups = [
            'upcoming' => $registrations->filter(fn ($r) => $active($r) && $r->event->ends_at->isFuture())->values(),
            'past' => $registrations->filter(fn ($r) => $active($r) && $r->event->ends_at->isPast())->reverse()->values(),
            'cancelled' => $registrations->reject($active)->values(),
        ];

        return view('registrations.index', [
            'groups' => $show === 'all' ? $groups : [$show => $groups[$show]],
            'counts' => array_map(fn ($group) => $group->count(), $groups) + ['all' => $registrations->count()],
            'show' => $show,
            'activeType' => $type,
            'search' => trim((string) $request->query('q')),
        ]);
    }

    /** Registers the attendee. Paid events also need how they paid and the payment reference, checked by staff. */
    public function store(Request $request, Event $event, RegistrationService $service): RedirectResponse
    {
        // Payment details are only checked when a seat can actually be taken; otherwise the reason it cannot is shown.
        $payment = (float) $event->ticket_price > 0 && $event->registrationState() === 'open' ? $request->validate(Registration::paymentRules(), [
            'payment_method.required' => 'Choose how you paid.',
            'payment_reference.required' => 'Enter the reference of your transfer or purchase order.',
            'payment_reference.regex' => 'Use letters, numbers, spaces and - / # . _ only.',
        ]) : [];

        try {
            $registration = $service->register($request->user(), $event, $payment);
        } catch (RegistrationException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('registrations.index')->with('success', $registration->isPending()
            ? 'Your seat for '.$event->title.' is held. We are checking your payment; your entry pass is issued as soon as it is verified. Reference '.$registration->reference_code.'.'
            : 'You are registered for '.$event->title.'. Reference '.$registration->reference_code.'. Your entry pass is ready to download.');
    }

    /**
     * Where one of the attendee's registrations stands. Polled by the page while a payment awaits verification,
     * so the card updates even without the live connection.
     */
    public function status(Request $request, Registration $registration): JsonResponse
    {
        $this->ensureOwner($request, $registration);
        $registration->loadMissing('event');

        return response()->json([
            'id' => $registration->id,
            'reference' => $registration->reference_code,
            'status' => $registration->status,
            'state' => $registration->transactionState(),
            'payment' => $registration->paymentLabel(),
            'refund' => $registration->refund_status ? Registration::REFUND_STATUSES[$registration->refund_status] : null,
            'event_cancelled' => $registration->event->status === 'cancelled',
        ])->header('Cache-Control', 'no-store');
    }

    /** The attendee asks for their money back on a cancelled registration, or one for a cancelled event. */
    public function requestRefund(Request $request, Registration $registration, PaymentService $payments): RedirectResponse
    {
        $this->ensureOwner($request, $registration);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']], [
            'reason.required' => 'Tell us briefly why you are asking for a refund.',
        ]);

        try {
            $payments->requestRefund($registration, $data['reason']);
        } catch (RegistrationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Refund requested for '.$registration->reference_code.'. We will let you know as soon as it is processed.');
    }

    public function destroy(Request $request, Registration $registration, RegistrationService $service): RedirectResponse
    {
        $this->ensureOwner($request, $registration);

        try {
            $service->cancel($registration);
        } catch (RegistrationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Your registration for '.$registration->event->title.' was cancelled.');
    }

    /** PDF entry pass with the QR code that gate staff scan. */
    public function pass(Request $request, Registration $registration): Response
    {
        $this->ensureOwner($request, $registration);
        abort_unless($registration->isConfirmed(), 403, 'This registration is not active, so no pass is available.');
        abort_if($registration->event->status === 'cancelled', 403, 'This event was cancelled, so its entry passes are no longer valid.');

        $registration->load(['user', 'event.chapter']);
        AuditLog::record('pass.downloaded', 'Downloaded the entry pass for "'.$registration->event->title.'" ('.$registration->reference_code.')', subject: $registration);

        return Pdf::loadView('pdf.pass', [
            'registration' => $registration,
            'qr' => QrCode::dataUri($registration->qr_token, 260),
        ])->setPaper('a5')->download('entry-pass-'.$registration->reference_code.'.pdf');
    }

    /** PDF attendance certificate, only for attendees who were checked in. */
    public function certificate(Request $request, Registration $registration): Response
    {
        $this->ensureOwner($request, $registration);
        abort_unless(
            $registration->canDownloadCertificate(),
            403,
            'Certificates are issued after the event ends, to attendees who were checked in at the venue.'
        );

        $registration->load(['user', 'event.chapter']);
        AuditLog::record('certificate.downloaded', 'Downloaded the attendance certificate for "'.$registration->event->title.'"', subject: $registration);

        return Pdf::loadView('pdf.certificate', [
            'heading' => 'Certificate of Attendance',
            'person' => $registration->user,
            'event' => $registration->event,
            'lead' => 'attended the '.strtolower($registration->event->typeLabel()),
            'topic' => null,
            'number' => $registration->reference_code,
            'note' => 'Attendance verified at the gate on '.$registration->checked_in_at->format('M j, Y'),
        ])
            ->setPaper('a4', 'landscape')
            ->download('certificate-'.$registration->reference_code.'.pdf');
    }

    private function ensureOwner(Request $request, Registration $registration): void
    {
        abort_unless($registration->user_id === $request->user()->id, 403);
    }
}
