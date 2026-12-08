<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Material;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\MaterialUploaded;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Workshop materials: private files released only to verified registrants. */
class MaterialController extends Controller
{
    public function download(Material $material): StreamedResponse
    {
        Gate::authorize('access-materials', $material->event);

        abort_unless(Storage::disk('local')->exists($material->path), 404, 'This file is no longer available.');
        AuditLog::record('material.downloaded', 'Downloaded "'.$material->title.'" from "'.$material->event->title.'"', subject: $material);

        return Storage::disk('local')->download($material->path, $material->original_name);
    }

    public function store(Request $request, Event $event): RedirectResponse
    {
        Gate::authorize('upload-materials', $event);

        if ($event->isReadOnly()) {
            return back()->with('error', $event->readOnlyReason());
        }

        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'file' => ['required', 'file', 'max:20480', 'mimes:pdf,ppt,pptx,doc,docx,xls,xlsx,zip,txt,png,jpg,jpeg'],
        ]);

        $file = $request->file('file');

        $material = $event->materials()->create([
            'uploaded_by' => $request->user()->id,
            'title' => $data['title'],
            'path' => $file->store('materials/'.$event->id, 'local'),
            'original_name' => mb_substr($file->getClientOriginalName(), -255), // column holds 255 characters
            'size' => $file->getSize(),
        ]);
        AuditLog::record('material.uploaded', 'Uploaded "'.$data['title'].'" to "'.$event->title.'"', subject: $material, new: $material->only(['title', 'original_name', 'size']));

        // Confirmed ticket holders hear about it.
        $holders = User::active()->whereKeyNot($request->user()->id)
            ->whereHas('registrations', fn ($q) => $q->where('event_id', $event->id)->where('status', Registration::CONFIRMED))->get();
        Notification::send($holders, new MaterialUploaded($material->setRelation('event', $event)));

        return back()->with('success', 'Material uploaded. Registered attendees can download it now.');
    }

    public function destroy(Material $material): RedirectResponse
    {
        Gate::authorize('upload-materials', $material->event);

        if ($material->event->isReadOnly()) {
            return back()->with('error', $material->event->readOnlyReason());
        }

        Storage::disk('local')->delete($material->path);
        $material->delete();
        AuditLog::record('material.removed', 'Removed material "'.$material->title.'" from "'.$material->event->title.'"', subject: $material, old: $material->only(['title', 'original_name']));

        return back()->with('success', 'Material removed.');
    }
}
