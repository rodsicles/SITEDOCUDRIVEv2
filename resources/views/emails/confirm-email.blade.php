@extends('emails.layouts.site')

@section('title', 'Confirm Your Email Address')

@section('content')
<p style="margin:0 0 14px;">Good day, {{ $recipientName }},</p>
<p style="margin:0 0 14px;">Please confirm this email address for your SITE DocuDrive account. Once confirmed, you will receive document requests, due-date reminders, submission updates, and announcements at this address, and you will be able to reset your own password.</p>
@include('emails.layouts.button', ['url' => $confirmUrl, 'label' => 'Confirm Email Address'])
<p style="margin:0 0 14px; font-size:13px; color:#68766f;">This link expires in 24 hours. If you did not add this email address to SITE DocuDrive, you may safely ignore this message.</p>
@endsection

@section('footer_note')
You are receiving this because this address was added to a SITE DocuDrive account.
@endsection
