@extends('emails.layouts.site')

@section('title', 'Reset Your Password')

@section('content')
<p style="margin:0 0 14px;">Good day, {{ $recipientName }},</p>
<p style="margin:0 0 14px;">We received a request to reset the password of your SITE DocuDrive account. Please use the button below to set a new password.</p>
@include('emails.layouts.button', ['url' => $resetUrl, 'label' => 'Reset Password'])
<p style="margin:0 0 14px; font-size:13px; color:#68766f;">This link can be used only once and expires in {{ $minutes }} minutes. If you did not request a password reset, you may safely ignore this email; your password will remain unchanged.</p>
@endsection

@section('footer_note')
You are receiving this because a password reset was requested for your SITE DocuDrive account.
@endsection
