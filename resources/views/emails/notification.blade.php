@extends('emails.layouts.site')

@section('title', $heading)

@section('content')
<p style="margin:0 0 14px;">Good day{{ $recipientName ? ', '.$recipientName : '' }},</p>
@foreach (preg_split("/\n\s*\n/", trim($body)) as $paragraph)
@if (trim($paragraph) !== '')
<p style="margin:0 0 14px;">{!! nl2br(e(trim($paragraph))) !!}</p>
@endif
@endforeach
@if ($actionUrl)
@include('emails.layouts.button', ['url' => $actionUrl, 'label' => 'Open in SITE DocuDrive'])
@endif
@endsection

@section('footer_note')
You are receiving this because your SITE DocuDrive account has a confirmed email address.
@endsection
