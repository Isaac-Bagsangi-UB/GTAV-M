{{--
    The speaker's upload form. With $event it uploads to that session; with $targets (events) it offers a choice.
    Validation errors come back in the "material" bag.
--}}
@php
    $materialErrors = $errors->getBag('material');
    $fixed = $event ?? null;
    $accept = '.'.str_replace(',', ',.', \App\Models\Material::MIMES);
@endphp
<form method="POST" action="{{ $fixed ? route('materials.store', $fixed) : route('speaker.materials.store') }}" enctype="multipart/form-data" class="sp-upload">
    @csrf
    @unless ($fixed)
        <div class="field">
            <label for="upload-event">Session</label>
            <select id="upload-event" name="event_id" required>
                @foreach ($targets as $target)
                    <option value="{{ $target->id }}" @selected((int) old('event_id') === $target->id)>{{ ($target->pivot->session_starts_at ?? $target->starts_at)->format('M j') }} · {{ $target->title }}{{ $target->parent ? ' ('.$target->parent->title.')' : '' }}{{ $target->pivot->topic ? ' · '.$target->pivot->topic : '' }}</option>
                @endforeach
            </select>
        </div>
    @endunless
    <div class="field">
        <label for="upload-title">Title</label>
        <input id="upload-title" name="title" maxlength="160" required value="{{ old('title') }}" placeholder="e.g. Presentation slides"
               @if ($materialErrors->has('title')) aria-invalid="true" aria-describedby="upload-title-error" @endif>
        @if ($materialErrors->has('title'))<div class="error" id="upload-title-error">{{ $materialErrors->first('title') }}</div>@endif
    </div>
    <div class="field">
        <label for="upload-file">File</label>
        <input id="upload-file" type="file" name="file" required accept="{{ $accept }}" aria-describedby="upload-file-help @if ($materialErrors->has('file')) upload-file-error @endif"
               @if ($materialErrors->has('file')) aria-invalid="true" @endif>
        <span class="muted small" id="upload-file-help">PDF, PowerPoint, Word, Excel, ZIP, text or images, up to {{ \App\Models\Material::MAX_KILOBYTES / 1024 }} MB. Organisers review each file before attendees see it.</span>
        @if ($materialErrors->has('file'))<div class="error" id="upload-file-error">{{ $materialErrors->first('file') }}</div>@endif
    </div>
    <button class="btn btn-primary btn-sm" type="submit">@include('partials.icon', ['name' => 'upload'])Submit file</button>
</form>
