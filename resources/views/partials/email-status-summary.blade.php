{{--
  Email binding follow-up for the Dean office / Coordinators. Shows status only, never addresses.
  Expects: $counts (EmailBindingService::employeeCounts), $filter (linked|pending|none|null), $baseRoute (list URL).
--}}
@php
    $notLinked = ($counts['none'] ?? 0) + ($counts['pending'] ?? 0);
    $links = ['' => 'All', 'none' => 'Not linked ('.($counts['none'] ?? 0).')', 'pending' => 'Pending ('.($counts['pending'] ?? 0).')', 'linked' => 'Linked ('.($counts['linked'] ?? 0).')'];
@endphp
<div class="email-status-summary" aria-label="Email notification status">
    <span><i class="fas fa-envelope" aria-hidden="true"></i>
        @if($notLinked > 0)
            <strong>{{ $notLinked }} of {{ $counts['total'] ?? 0 }}</strong> {{ $notLinked === 1 ? 'account has' : 'accounts have' }} not confirmed an email and will miss email notifications.
        @else
            All {{ $counts['total'] ?? 0 }} accounts have a confirmed email.
        @endif
    </span>
    @foreach($links as $value => $label)
        <a href="{{ $value === '' ? $baseRoute : $baseRoute.'?email='.$value }}" class="{{ ($filter ?? '') === $value ? 'is-active' : '' }}"
           @if(($filter ?? '') === $value) aria-current="true" @endif>{{ $label }}</a>
    @endforeach
</div>
