{{--
    The page's "create" action as a round floating button, shown on phones only (below 768px), where the page-head
    button with the class has-fab is hidden instead. Keeps clear of content: the page gets extra bottom padding.
    Rendered after <main> (the stack "fab" in layouts/app), because the page-in animation gives <main> a transform,
    which would pin a fixed element to the page instead of the screen.
    Expects: $href, $label (e.g. "New event").
--}}
@push('fab')
<a class="btn btn-primary btn-fab" href="{{ $href }}" aria-label="{{ $label }}">
    @include('partials.icon', ['name' => 'plus'])
    <span class="btn-fab-label">{{ $label }}</span>
</a>
@endpush
