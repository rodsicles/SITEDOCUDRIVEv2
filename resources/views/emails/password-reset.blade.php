<x-mail::message>
Hello {{ $recipientName }},

We received a request to reset your SITE DocuDrive password. Use the button below to choose a new one.

<x-mail::button :url="$resetUrl" color="success">
Reset password
</x-mail::button>

This link works once and expires in {{ $minutes }} minutes. If you did not request this, ignore this email; your password will not change.

{{ config('app.name') }}
</x-mail::message>
