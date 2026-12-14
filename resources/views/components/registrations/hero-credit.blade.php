{{-- Private confirmation only. RegistrationConfirmation supplies a checked link or generic fallback. --}}
@props(['origin', 'status', 'xp', 'eventName', 'link'])

<p>Explore the <a href="{{ $origin }}/">Tabletop Gaymers Hero program</a>. Participation is entirely optional.</p>
@if ($link !== null)
    <p><a href="{{ $link }}">{{ $status === 'invitation_ready' ? 'Accept your Hero invitation' : 'Complete your Hero registration' }}</a></p>
@endif
@if ($xp !== null)
    <p>{{ $xp === 'recorded' ? 'We recorded' : 'We already recorded' }} your ribbon bonus credit{{ $eventName !== null ? ' for '.$eventName : '' }}.</p>
    <p>Pending XP applies once you verify your email address and complete the Hero Registration quest.</p>
@endif
