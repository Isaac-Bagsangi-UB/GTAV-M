{{--
    A confirmation dialog that also asks why: used for suspending, deactivating and cancelling. It is opened by a
    button with data-dialog-open="{{ $id }}"; "Go back", Escape and the backdrop close it without doing anything.
    Expects: $id, $title, $body, $action (form URL), $reasonHint, $reasonRequired, $submit; optional $method (default PATCH).
--}}
<dialog class="dialog reason-dialog" id="{{ $id }}" aria-labelledby="{{ $id }}-title" aria-describedby="{{ $id }}-body">
    <form method="POST" action="{{ $action }}">
        @csrf
        @method($method ?? 'PATCH')
        <h2 id="{{ $id }}-title">{{ $title }}</h2>
        <p id="{{ $id }}-body">{{ $body }}</p>
        <div class="field">
            <label for="{{ $id }}-reason">Reason{{ $reasonRequired ? '' : ' (optional)' }}</label>
            <textarea id="{{ $id }}-reason" name="reason" rows="3" maxlength="500" @if ($reasonRequired) required minlength="5" @endif aria-describedby="{{ $id }}-hint"></textarea>
            <div class="hint" id="{{ $id }}-hint">{{ $reasonHint }}</div>
        </div>
        <div class="actions">
            <button class="btn" type="button" data-dialog-close>@include('partials.icon', ['name' => 'back'])Go back</button>
            <button class="btn btn-danger" type="submit">{{ $submit }}</button>
        </div>
    </form>
</dialog>
