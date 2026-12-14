<x-mail::message>
Hello {{ $recipientName }},

Please confirm this email address for your SITE DocuDrive account. Once confirmed, you will receive document requests, due-date reminders, submission updates, and announcements here, and you can reset your own password.

<x-mail::button :url="$confirmUrl" color="success">
Confirm email address
</x-mail::button>

This link expires in 24 hours. If you did not add this email to SITE DocuDrive, you can ignore this message.

{{ config('app.name') }}
</x-mail::message>
