{{--
    What an administrator can do with one account, offered only when its status allows it:
    active → suspend, deactivate; pending verification → deactivate; suspended → reactivate, deactivate;
    deactivated → reactivate. Changing access is offered unless the account is deactivated. Nothing that blocks an
    account is offered for your own.

    $mode 'menu' (table rows): a "More actions" menu, with destructive items last and in red.
    $mode 'buttons' (account page): the same actions as buttons.
    Suspend and deactivate open a dialog that asks for the reason (required) and is itself the confirmation;
    reactivating asks for a confirmation. The dialogs sit outside the menu, so they can open after it closes.
    Expects $user; $mode defaults to 'buttons'.
--}}
@use('App\Models\User')
@php
    $mode ??= 'buttons';
    $status = $user->accountStatus();
    $isSelf = $user->is(auth()->user());
    $canChangeAccess = $status !== User::STATUS_DEACTIVATED;
    $canSuspend = ! $isSelf && $status === User::STATUS_ACTIVE;
    $canDeactivate = ! $isSelf && in_array($status, [User::STATUS_ACTIVE, User::STATUS_PENDING, User::STATUS_SUSPENDED], true);
    $canReactivate = ! $isSelf && in_array($status, [User::STATUS_SUSPENDED, User::STATUS_DEACTIVATED], true);
    $who = $user->name.' (#'.$user->id.')';
    $itemClass = $mode === 'menu' ? 'row-menu-item' : 'btn btn-sm';
@endphp

@if ($mode === 'menu')
    <details class="row-menu" data-row-menu>
        <summary class="btn btn-sm row-menu-toggle" aria-label="More actions for {{ $who }}" title="More actions">@include('partials.icon', ['name' => 'more'])</summary>
        <div class="row-menu-list" role="menu" aria-label="Actions for {{ $who }}">
            @if ($canChangeAccess)
                <a class="row-menu-item" role="menuitem" href="{{ route('admin.users.edit', $user) }}">@include('partials.icon', ['name' => 'shield'])Change role or chapter</a>
            @endif
            @if ($canReactivate)
                <form method="POST" action="{{ route('admin.users.reactivate', $user) }}" data-no-loading
                      data-confirm="Reactivate {{ $user->name }} ({{ $user->email }})? They can sign in again with the same role, chapter and history." data-confirm-action="Reactivate">
                    @csrf
                    @method('PATCH')
                    <button class="row-menu-item is-positive" role="menuitem" type="submit">@include('partials.icon', ['name' => 'refresh'])Reactivate</button>
                </form>
            @endif
            @if ($canSuspend || $canDeactivate)
                <div class="row-menu-sep" role="separator"></div>
            @endif
            @if ($canSuspend)
                <button class="row-menu-item is-danger" role="menuitem" type="button" data-dialog-open="suspend-{{ $user->id }}">@include('partials.icon', ['name' => 'clock'])Suspend…</button>
            @endif
            @if ($canDeactivate)
                <button class="row-menu-item is-danger" role="menuitem" type="button" data-dialog-open="deactivate-{{ $user->id }}">@include('partials.icon', ['name' => 'lock'])Deactivate…</button>
            @endif
            @if (! $canChangeAccess && ! $canReactivate && ! $canSuspend && ! $canDeactivate)
                <p class="row-menu-empty">{{ $isSelf ? 'Your own account is managed from your profile.' : 'No actions available.' }}</p>
            @endif
        </div>
    </details>
@else
    @if ($canChangeAccess)
        <a class="btn btn-sm" href="{{ route('admin.users.edit', $user) }}">@include('partials.icon', ['name' => 'shield'])Change role or chapter</a>
    @endif
    @if ($canReactivate)
        <form method="POST" action="{{ route('admin.users.reactivate', $user) }}"
              data-confirm="Reactivate {{ $user->name }} ({{ $user->email }})? They can sign in again with the same role, chapter and history." data-confirm-action="Reactivate">
            @csrf
            @method('PATCH')
            <button class="btn btn-sm btn-success" type="submit">@include('partials.icon', ['name' => 'refresh'])Reactivate</button>
        </form>
    @endif
    @if ($canSuspend)
        <button class="btn btn-sm btn-danger" type="button" data-dialog-open="suspend-{{ $user->id }}">@include('partials.icon', ['name' => 'clock'])Suspend…</button>
    @endif
    @if ($canDeactivate)
        <button class="btn btn-sm btn-danger" type="button" data-dialog-open="deactivate-{{ $user->id }}">@include('partials.icon', ['name' => 'lock'])Deactivate…</button>
    @endif
@endif

@if ($canSuspend)
    @include('admin.users.partials.reason-dialog', [
        'id' => 'suspend-'.$user->id,
        'title' => 'Suspend this account?',
        'body' => $user->name.' ('.$user->email.', #'.$user->id.') is signed out at once and cannot sign in until an administrator reactivates the account. Nothing is deleted.',
        'action' => route('admin.users.suspend', $user),
        'reasonHint' => 'Required. Kept in the audit log and shown to '.$user->first_name.' when they try to sign in.',
        'reasonRequired' => true,
        'submit' => 'Suspend account',
    ])
@endif
@if ($canDeactivate)
    @include('admin.users.partials.reason-dialog', [
        'id' => 'deactivate-'.$user->id,
        'title' => 'Deactivate this account?',
        'body' => $user->name.' ('.$user->email.', #'.$user->id.') is signed out and cannot sign in. Registrations, payments and history are kept, and the account can be reactivated later.',
        'action' => route('admin.users.deactivate', $user),
        'reasonHint' => 'Required. Kept in the audit log.',
        'reasonRequired' => true,
        'submit' => 'Deactivate account',
    ])
@endif
