{{--
    A person's round profile picture, or their initials on gold when they have not added one.
    Expects: $user. Optional: $size ('sm' for the menu bar, 'lg' for the profile page).
--}}
@php
    $size ??= 'sm';
    $photo = $user->photoUrl();
@endphp
<span @class(['avatar', 'avatar-'.$size, 'has-photo' => $photo]) aria-hidden="true">
    @if ($photo)
        <img src="{{ $photo }}" alt="" width="96" height="96" decoding="async">
    @else
        {{ $user->initials() }}
    @endif
</span>
