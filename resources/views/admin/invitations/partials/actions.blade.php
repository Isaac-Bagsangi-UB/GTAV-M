{{--
    What an administrator can do with one invitation, offered only when its status allows it:
    pending → resend, expire now, cancel; expired → resend; accepted and cancelled → nothing.
    $mode 'menu' (table rows): a "More actions" menu, with cancelling last and in red.
    $mode 'buttons' (invitation page): the same actions as buttons.
    Resend and expire ask for a confirmation; cancel opens a dialog with an optional reason.
    Expects $invitation; $mode defaults to 'buttons'.
--}}
@php
    $mode ??= 'buttons';
    $canResend = $invitation->canBeResent();
    $canClose = $invitation->isPending();
    $resendConfirm = 'Send the invitation to '.$invitation->email.' again? A new link is emailed and any earlier link stops working.';
    $expireConfirm = 'Expire the invitation to '.$invitation->email.' now? Its link stops working; you can resend it later.';
@endphp

@if ($mode === 'menu')
    <details class="row-menu" data-row-menu>
        <summary class="btn btn-sm row-menu-toggle" aria-label="More actions for the invitation to {{ $invitation->email }}" title="More actions">@include('partials.icon', ['name' => 'more'])</summary>
        <div class="row-menu-list" role="menu" aria-label="Actions for the invitation to {{ $invitation->email }}">
            @if ($canResend)
                <form method="POST" action="{{ route('admin.invitations.resend', $invitation) }}" data-no-loading data-confirm="{{ $resendConfirm }}" data-confirm-action="Resend">
                    @csrf
                    <button class="row-menu-item" role="menuitem" type="submit">@include('partials.icon', ['name' => 'mail'])Resend invitation</button>
                </form>
            @endif
            @if ($canClose)
                <form method="POST" action="{{ route('admin.invitations.expire', $invitation) }}" data-no-loading data-confirm="{{ $expireConfirm }}" data-confirm-action="Expire now">
                    @csrf
                    <button class="row-menu-item" role="menuitem" type="submit">@include('partials.icon', ['name' => 'clock'])Expire now</button>
                </form>
                <div class="row-menu-sep" role="separator"></div>
                <button class="row-menu-item is-danger" role="menuitem" type="button" data-dialog-open="cancel-invitation-{{ $invitation->id }}">@include('partials.icon', ['name' => 'close'])Cancel invitation…</button>
            @endif
            @if (! $canResend && ! $canClose)
                <p class="row-menu-empty">This invitation was {{ strtolower($invitation->statusLabel()) }}. Nothing more can be done with it.</p>
            @endif
        </div>
    </details>
@else
    @if ($canResend)
        <form method="POST" action="{{ route('admin.invitations.resend', $invitation) }}" data-confirm="{{ $resendConfirm }}" data-confirm-action="Resend">
            @csrf
            <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'mail'])Resend invitation</button>
        </form>
    @endif
    @if ($canClose)
        <form method="POST" action="{{ route('admin.invitations.expire', $invitation) }}" data-confirm="{{ $expireConfirm }}" data-confirm-action="Expire now">
            @csrf
            <button class="btn btn-sm" type="submit">@include('partials.icon', ['name' => 'clock'])Expire now</button>
        </form>
        <button class="btn btn-sm btn-danger" type="button" data-dialog-open="cancel-invitation-{{ $invitation->id }}">@include('partials.icon', ['name' => 'close'])Cancel invitation…</button>
    @endif
@endif

@if ($canClose)
    @include('admin.users.partials.reason-dialog', [
        'id' => 'cancel-invitation-'.$invitation->id,
        'title' => 'Cancel this invitation?',
        'body' => 'The link sent to '.$invitation->email.' stops working at once. No account is affected, and the invitation stays in the history.',
        'action' => route('admin.invitations.cancel', $invitation),
        'method' => 'POST',
        'reasonHint' => 'Kept in the invitation history.',
        'reasonRequired' => false,
        'submit' => 'Cancel invitation',
    ])
@endif
