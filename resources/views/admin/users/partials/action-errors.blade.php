{{-- Refusals from actions that have no form field on the page (suspend, deactivate, resend, cancel...). --}}
@foreach (['reason', 'role', 'invitation', 'email', 'chapter_id'] as $field)
    @error($field)
        <div class="flash flash-error" role="alert">{{ $message }}</div>
    @enderror
@endforeach
