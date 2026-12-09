{{--
    Invitations waiting for the speaker's reply, and the proposals they sent. Shown above the sessions so a pending
    answer is not missed. Expects $invitations (events, pivot status "invited") and $proposals (SpeakerProposal, with event).
--}}
@if ($invitations->isNotEmpty() || $proposals->isNotEmpty())
    <section class="ss-requests" id="speaker-requests" aria-labelledby="speaker-requests-title">
        <h2 id="speaker-requests-title" class="sr-only">Invitations and proposals</h2>

        @if ($invitations->isNotEmpty())
            <div class="ss-request-group">
                <h3>@include('partials.icon', ['name' => 'mic'])Invitations awaiting your reply <span class="badge badge-speaker-invited">{{ $invitations->count() }}</span></h3>
                <ul class="ss-request-list">
                    @foreach ($invitations as $invitation)
                        <li class="ss-request">
                            <div>
                                <a href="{{ route('speaker.sessions.show', $invitation) }}"><strong>{{ $invitation->title }}</strong></a>
                                <p class="small muted">{{ $invitation->dateRange() }} · {{ $invitation->venue }}{{ $invitation->city ? ', '.$invitation->city : '' }}@if ($invitation->pivot->topic) · Topic: {{ $invitation->pivot->topic }}@endif</p>
                            </div>
                            @if ($replyBlocker = $invitation->speakerReplyBlocker())
                                <p class="small muted">{{ $replyBlocker }}</p>
                            @else
                                <div class="row-actions">
                                    <form method="POST" action="{{ route('speaker.invitations.accept', $invitation) }}">
                                        @csrf
                                        <button class="btn btn-primary btn-sm" type="submit" aria-label="Accept the invitation to {{ $invitation->title }}">@include('partials.icon', ['name' => 'check'])Accept</button>
                                    </form>
                                    <details class="row-reject">
                                        <summary class="btn btn-ghost btn-sm" aria-label="Decline the invitation to {{ $invitation->title }}">Decline</summary>
                                        <form method="POST" action="{{ route('speaker.invitations.decline', $invitation) }}" class="row-reject-form">
                                            @csrf
                                            <label for="decline-{{ $invitation->id }}">Note for the organisers (optional)</label>
                                            <textarea id="decline-{{ $invitation->id }}" name="response_note" rows="2" maxlength="500"></textarea>
                                            <button class="btn btn-danger btn-sm" type="submit">Decline invitation</button>
                                        </form>
                                    </details>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($proposals->isNotEmpty())
            <div class="ss-request-group">
                <h3>@include('partials.icon', ['name' => 'file'])My proposals</h3>
                <ul class="ss-request-list">
                    @foreach ($proposals as $proposal)
                        <li class="ss-request">
                            <div>
                                <strong>{{ $proposal->topic }}</strong>
                                <span class="badge badge-proposal-{{ $proposal->status }}">{{ $proposal->statusLabel() }}</span>
                                <p class="small muted"><a href="{{ route('events.show', $proposal->event) }}">{{ $proposal->event->title }}</a> · {{ $proposal->event->dateRange() }}</p>
                                @if ($proposal->status === 'declined' && $proposal->decision_note)
                                    <p class="small">Note from the organisers: {{ $proposal->decision_note }}</p>
                                @endif
                            </div>
                            @if ($proposal->isPending())
                                <form method="POST" action="{{ route('speaker.proposals.withdraw', $proposal) }}" data-confirm="Withdraw your proposal “{{ $proposal->topic }}”?" data-confirm-action="Withdraw proposal">
                                    @csrf
                                    <button class="btn btn-ghost btn-sm" type="submit">Withdraw</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>
@endif
