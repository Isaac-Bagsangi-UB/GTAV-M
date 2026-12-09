{{-- An account's status as a coloured badge. Expects $user. --}}
<span class="badge um-status um-status-{{ $user->accountStatus() }}">{{ $user->statusLabel() }}</span>
