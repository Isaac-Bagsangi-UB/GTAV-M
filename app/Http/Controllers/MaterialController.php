<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Material;
use App\Models\Registration;
use App\Models\SpeakerAssignment;
use App\Models\User;
use App\Notifications\MaterialReviewed;
use App\Notifications\MaterialSubmitted;
use App\Notifications\MaterialUploaded;
use App\Support\Recipients;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Workshop materials, kept on the private disk.
 *
 * Organisers (the event's chapter managers and administrators) publish files straight away. A confirmed guest speaker
 * submits files for review: they stay visible only to the speaker and the organisers until an organiser approves them,
 * and the speaker can replace or remove their own files until the event ends or their materials deadline passes.
 */
class MaterialController extends Controller
{
    public function download(Material $material): StreamedResponse
    {
        Gate::authorize('download-material', $material);

        abort_unless(Storage::disk('local')->exists($material->path), 404, 'This file is no longer available.');
        AuditLog::record('material.downloaded', 'Downloaded "'.$material->title.'" from "'.$material->event->title.'"', subject: $material);

        return Storage::disk('local')->download($material->path, $material->original_name);
    }

    public function store(Request $request, Event $event): RedirectResponse
    {
        Gate::authorize('upload-materials', $event);
        $user = $request->user();
        $isOrganiser = Gate::allows('manage-event', $event);

        if ($blocker = $this->changeBlocker($user, $event, $isOrganiser)) {
            return back()->with('error', $blocker);
        }

        $data = $this->validateFile($request, titleRequired: true);
        $file = $request->file('file');

        $material = $event->materials()->create([
            'uploaded_by' => $user->id,
            'title' => $data['title'],
            'path' => $file->store('materials/'.$event->id, 'local'),
            'original_name' => $this->originalName($file),
            'size' => $file->getSize(),
            'status' => $isOrganiser ? Material::APPROVED : Material::PENDING,
        ]);
        $material->setRelation('event', $event);
        AuditLog::record('material.uploaded', 'Uploaded "'.$data['title'].'" to "'.$event->title.'"'.($isOrganiser ? '' : ' for review'), subject: $material, new: $material->only(['title', 'original_name', 'size', 'status']));

        if ($isOrganiser) {
            $this->announceToTicketHolders($material, $user);

            return back()->with('success', 'Material uploaded. Registered attendees can download it now.');
        }

        $this->askForReview($material, $user);

        return back()->with('success', 'Material submitted. The organisers review it before attendees can see it.');
    }

    /**
     * The upload form on the speaker's materials page, where the session is chosen from a list. Only one of the
     * speaker's own confirmed sessions can be chosen; any other id is simply not found.
     */
    public function storeForSession(Request $request): RedirectResponse
    {
        $event = $request->user()->sessions()->whereKey($request->integer('event_id'))->firstOrFail();

        return $this->store($request, $event);
    }

    /**
     * Swaps the file (and optionally the title) of a submission. The new file is stored before the old one is
     * removed, so a failed upload never loses the current version. A speaker's replaced file goes back to review.
     */
    public function replace(Request $request, Material $material): RedirectResponse
    {
        $user = $request->user();
        $event = $material->event;
        $isOrganiser = Gate::allows('manage-event', $event);
        abort_unless($isOrganiser || $material->uploaded_by === $user->id, 404);

        if ($blocker = $this->changeBlocker($user, $event, $isOrganiser)) {
            return back()->with('error', $blocker);
        }

        $data = $this->validateFile($request, titleRequired: false);
        $file = $request->file('file');
        $oldPath = $material->path;
        $newPath = $file->store('materials/'.$event->id, 'local');
        $backToReview = ! $isOrganiser;

        DB::transaction(function () use ($material, $data, $file, $newPath, $backToReview) {
            $material->forceFill(array_filter([
                'title' => $data['title'] ?? null,
                'path' => $newPath,
                'original_name' => $this->originalName($file),
                'size' => $file->getSize(),
            ], fn ($value) => $value !== null) + ($backToReview ? [
                'status' => Material::PENDING, 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null,
            ] : []))->save();
        });
        Storage::disk('local')->delete($oldPath);
        AuditLog::record('material.replaced', 'Replaced the file of "'.$material->title.'" for "'.$event->title.'"', subject: $material, new: $material->only(['original_name', 'size', 'status']));

        if ($backToReview) {
            $this->askForReview($material, $user);

            return back()->with('success', 'New version submitted. It goes back to the organisers for review.');
        }

        return back()->with('success', 'File replaced.');
    }

    public function destroy(Request $request, Material $material): RedirectResponse
    {
        $user = $request->user();
        $event = $material->event;
        $isOrganiser = Gate::allows('manage-event', $event);
        abort_unless($isOrganiser || ($material->uploaded_by === $user->id && Gate::allows('upload-materials', $event)), 403);

        if ($blocker = $this->changeBlocker($user, $event, $isOrganiser)) {
            return back()->with('error', $blocker);
        }

        Storage::disk('local')->delete($material->path);
        $material->delete();
        AuditLog::record('material.removed', 'Removed material "'.$material->title.'" from "'.$event->title.'"', subject: $material, old: $material->only(['title', 'original_name']));

        return back()->with('success', 'Material removed.');
    }

    /** An organiser approves a speaker's submission (it is published to attendees) or asks for changes with a note. */
    public function review(Request $request, Material $material): RedirectResponse
    {
        $event = $material->event;
        Gate::authorize('manage-event', $event);

        if ($event->isReadOnly()) {
            return back()->with('error', $event->readOnlyReason());
        }

        $data = $request->validateWithBag('review', [
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'review_note' => ['nullable', 'required_if:decision,reject', 'string', 'max:500'],
        ], [
            'review_note.required_if' => 'Tell the speaker what to change.',
        ]);
        $approve = $data['decision'] === 'approve';

        $reviewed = DB::transaction(function () use ($request, $material, $approve, $data) {
            $locked = Material::whereKey($material->id)->lockForUpdate()->first();
            if (! $locked?->isPending()) {
                return null;
            }
            $locked->forceFill([
                'status' => $approve ? Material::APPROVED : Material::REJECTED,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => $data['review_note'] ?? null,
            ])->save();

            return $locked;
        });

        if (! $reviewed) {
            return back()->with('error', 'This file has already been reviewed, replaced or removed.');
        }

        $reviewed->setRelation('event', $event);
        AuditLog::record(
            $approve ? 'material.approved' : 'material.rejected',
            ($approve ? 'Approved' : 'Asked for changes to').' "'.$reviewed->title.'" for "'.$event->title.'"'.($approve ? '' : ': '.$reviewed->review_note),
            subject: $reviewed,
            new: ['status' => $reviewed->status],
        );

        $uploader = User::active()->find($reviewed->uploaded_by);
        $uploader?->notify(new MaterialReviewed($reviewed));
        if ($approve) {
            $this->announceToTicketHolders($reviewed, $request->user());
        }

        return back()->with('success', $approve ? 'Approved. Registered attendees can download it now.' : 'The speaker has been asked for changes.');
    }

    /** Organisers may change materials until the event is archived; speakers only within their own window. */
    private function changeBlocker(User $user, Event $event, bool $isOrganiser): ?string
    {
        if ($isOrganiser) {
            return $event->isReadOnly() ? $event->readOnlyReason() : null;
        }

        /** @var SpeakerAssignment|null $assignment */
        $assignment = $event->speakerInvitations()->whereKey($user->id)->first()?->pivot;

        return $event->speakerMaterialsBlocker($assignment);
    }

    /**
     * @return array{title?: string|null, file: UploadedFile}
     */
    private function validateFile(Request $request, bool $titleRequired): array
    {
        return $request->validateWithBag('material', [
            'title' => [$titleRequired ? 'required' : 'nullable', 'string', 'max:160'],
            'file' => ['required', 'file', 'max:'.Material::MAX_KILOBYTES, 'mimes:'.Material::MIMES],
        ], [
            'file.mimes' => 'Upload a PDF, PowerPoint, Word, Excel, ZIP, text or image file.',
            'file.max' => 'The file can be at most '.(Material::MAX_KILOBYTES / 1024).' MB.',
        ]);
    }

    private function originalName(UploadedFile $file): string
    {
        return mb_substr(basename($file->getClientOriginalName()), -255); // the column holds 255 characters
    }

    /** Confirmed ticket holders hear about a newly published file. */
    private function announceToTicketHolders(Material $material, User $actor): void
    {
        $holders = User::active()->whereKeyNot($actor->id)
            ->whereHas('registrations', fn ($q) => $q->where('event_id', $material->event_id)->where('status', Registration::CONFIRMED))->get();
        Notification::send($holders, new MaterialUploaded($material));
    }

    /** The speaker gets a receipt; the event's organisers get a file to review. */
    private function askForReview(Material $material, User $speaker): void
    {
        $speaker->notify(new MaterialSubmitted($material, forOrganisers: false));
        Notification::send(Recipients::eventOrganisers($material->event), new MaterialSubmitted($material, forOrganisers: true));
    }
}
