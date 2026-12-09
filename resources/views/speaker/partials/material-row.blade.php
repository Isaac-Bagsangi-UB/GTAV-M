{{--
    One of the speaker's own files, with its status and (while allowed) replace and remove actions.
    Expects $material (with event) and $locked (null, or the reason the speaker can no longer change files).
--}}
<li class="sp-file">
    <span class="sp-file-type" aria-hidden="true">{{ $material->typeLabel() }}</span>
    <div class="sp-file-main">
        <a data-download href="{{ route('materials.download', $material) }}"><strong>{{ $material->title }}</strong></a>
        <span class="badge badge-material-{{ $material->status }}">{{ $material->statusLabel() }}</span>
        <p class="muted small">{{ $material->original_name }} · {{ $material->sizeLabel() }} · {{ $material->updated_at->format('M j, Y g:i A') }}@if (! empty($showEvent)) · {{ $material->event->title }}@if ($material->event->relationLoaded('parent') && $material->event->parent) ({{ $material->event->parent->title }})@endif @endif</p>
        @if ($material->status === 'rejected' && $material->review_note)
            <p class="small sp-warn">Changes requested: {{ $material->review_note }}</p>
        @endif
    </div>
    @if (! $locked)
        <div class="row-actions">
            <details class="row-reject sp-replace">
                <summary class="btn btn-sm" aria-label="Replace the file of {{ $material->title }}">@include('partials.icon', ['name' => 'refresh'])Replace</summary>
                <form method="POST" action="{{ route('materials.replace', $material) }}" enctype="multipart/form-data" class="row-reject-form">
                    @csrf
                    <label for="replace-{{ $material->id }}">New version of “{{ $material->title }}”</label>
                    <input id="replace-{{ $material->id }}" type="file" name="file" required accept=".{{ str_replace(',', ',.', \App\Models\Material::MIMES) }}">
                    <span class="muted small">It goes back to the organisers for review.</span>
                    <button class="btn btn-primary btn-sm" type="submit">Upload new version</button>
                </form>
            </details>
            <form method="POST" action="{{ route('materials.destroy', $material) }}" data-confirm="Remove “{{ $material->title }}”? The organisers will no longer see it." data-confirm-action="Remove file">
                @csrf
                @method('DELETE')
                <button class="btn btn-sm btn-ghost" type="submit" aria-label="Remove {{ $material->title }}">@include('partials.icon', ['name' => 'trash'])Remove</button>
            </form>
        </div>
    @endif
</li>
