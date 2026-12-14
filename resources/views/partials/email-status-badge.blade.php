{{-- Email binding status pill. Expects: $status = linked|pending|none (User::emailStatus()). --}}
@php
    [$label, $icon] = match ($status ?? 'none') {
        'linked' => ['Email linked', 'fa-circle-check'],
        'pending' => ['Pending confirmation', 'fa-hourglass-half'],
        default => ['Email not linked', 'fa-envelope-open'],
    };
@endphp
<span class="email-status email-status--{{ $status ?? 'none' }}"><i class="fas {{ $icon }}" aria-hidden="true"></i> {{ $label }}</span>
