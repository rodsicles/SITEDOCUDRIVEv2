<x-mail::message>
Hello{{ $recipientName ? ' '.$recipientName : '' }},

{{ $body }}

@if($actionUrl)
<x-mail::button :url="$actionUrl" color="success">
Open in SITE DocuDrive
</x-mail::button>
@endif

You are receiving this because your SITE DocuDrive account has a confirmed email address.

{{ config('app.name') }}
</x-mail::message>
