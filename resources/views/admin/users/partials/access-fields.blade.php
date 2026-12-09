{{--
    Role and chapter, used when inviting someone and when changing an account's access. The chapter is asked for only
    when the role works within one (Regional Chapter Manager, Venue Gate Staff): the field then appears and is required;
    for any other role it is hidden, disabled and not sent, and the server ignores it anyway. Without JavaScript the
    field stays visible and the server's rules still apply.
    Expects: $role (selected role, or null to make the administrator choose one), $chapterId (selected chapter or null), $chapters, and optionally $roleLocked.
--}}
@php
    $roleLocked ??= false;
    $chapterRoles = \App\Models\User::CHAPTER_ROLES;
    $needsChapter = in_array($role, $chapterRoles, true);
@endphp
<div class="field-row" data-access-fields data-chapter-roles="{{ implode(',', $chapterRoles) }}">
    <div class="field">
        <label for="role">Role</label>
        <select id="role" name="role" required data-role-select aria-describedby="role-hint" @disabled($roleLocked)>
            @unless ($role)
                <option value="" disabled selected>Select a role</option>
            @endunless
            @foreach (\App\Models\User::ROLES as $value => $label)
                <option value="{{ $value }}" @selected($role === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @if ($roleLocked)
            <input type="hidden" name="role" value="{{ $role }}">
            <div class="hint" id="role-hint">You cannot change your own role. Ask another administrator.</div>
        @else
            <div class="hint" id="role-hint">Regional Chapter Managers and Venue Gate Staff work within one chapter. Other roles cover every chapter.</div>
        @endif
        @error('role') <div class="error">{{ $message }}</div> @enderror
    </div>
    <div class="field" data-chapter-field>
        <label for="chapter_id">Chapter</label>
        <select id="chapter_id" name="chapter_id" @required($needsChapter) aria-describedby="chapter-hint @error('chapter_id') chapter-error @enderror" @error('chapter_id') aria-invalid="true" @enderror>
            <option value="" disabled @selected(! $chapterId)>Select a chapter</option>
            @foreach ($chapters as $chapter)
                <option value="{{ $chapter->id }}" @selected((int) $chapterId === $chapter->id)>{{ $chapter->name }}{{ $chapter->status !== \App\Models\Chapter::ACTIVE ? ' ('.strtolower(\App\Models\Chapter::STATUSES[$chapter->status]).', current)' : '' }}</option>
            @endforeach
        </select>
        <div class="hint" id="chapter-hint">Limits what this person can see, manage or scan. Only active chapters are listed.</div>
        @error('chapter_id') <div class="error" id="chapter-error">{{ $message }}</div> @enderror
    </div>
</div>
