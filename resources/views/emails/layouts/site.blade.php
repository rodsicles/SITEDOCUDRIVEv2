{{--
    Shared SITE DocuDrive email layout (HTML part).
    Header: SITE logo, School of Information Technology and Engineering, St. Paul University Philippines.
    Child views set: @section('title'), @section('content'), optional @section('footer_note').
    Styles are inline and table-based because most email clients ignore <style> blocks and flexbox.
--}}
@php
    // email-logo.png is the SITE seal cropped square and sized 160x160 (shown at 72px, sharp on high-DPI screens).
    $logoPath = public_path('images/email-logo.png');
    // Embed the logo when sending (works without a public URL); fall back to the asset URL for previews.
    $logoSrc = asset('images/email-logo.png');
    if (isset($message) && is_file($logoPath)) {
        try {
            $logoSrc = $message->embed($logoPath);
        } catch (\Throwable $e) {
            report($e);
        }
    }
    $font = "'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <title>@yield('title')</title>
</head>
<body style="margin:0; padding:0; background-color:#eef2ef; -webkit-text-size-adjust:100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#eef2ef;">
    <tr>
        <td align="center" style="padding:32px 12px 40px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px; background-color:#ffffff; border:1px solid #dfe7e2; border-radius:12px; overflow:hidden;">
                {{-- Brand band --}}
                <tr><td style="height:6px; line-height:6px; font-size:0; background-color:#0d5c3b;">&nbsp;</td></tr>

                {{-- Header --}}
                <tr>
                    <td align="center" style="padding:28px 32px 22px; border-bottom:1px solid #e6ece8;">
                        <img src="{{ $logoSrc }}" width="72" height="72" alt="SITE logo" style="display:block; width:72px; height:72px; max-width:72px; margin:0 auto 12px; border:0; outline:none; text-decoration:none;">
                        <p style="margin:0; font-family:{!! $font !!}; font-size:17px; line-height:1.35; font-weight:600; color:#0d5c3b;">School of Information Technology and Engineering</p>
                        <p style="margin:5px 0 0; font-family:{!! $font !!}; font-size:13px; line-height:1.4; font-weight:400; color:#68766f; letter-spacing:0.3px;">St. Paul University Philippines</p>
                    </td>
                </tr>

                {{-- Body --}}
                <tr>
                    <td style="padding:28px 36px 12px; font-family:{!! $font !!}; font-size:15px; line-height:1.65; font-weight:400; color:#2a2a2a;">
                        <p style="margin:0 0 18px; font-size:19px; line-height:1.35; font-weight:600; color:#1f2a24;">@yield('title')</p>
                        @yield('content')
                        <p style="margin:22px 0 0;">Respectfully,<br>SITE DocuDrive<br><span style="font-size:13px; color:#68766f;">School of Information Technology and Engineering</span></p>
                    </td>
                </tr>

                {{-- Footer --}}
                <tr>
                    <td align="center" style="padding:18px 32px; background-color:#f7faf8; border-top:1px solid #e6ece8; font-family:{!! $font !!}; font-size:12px; line-height:1.6; color:#7b8781;">
                        @hasSection('footer_note')
                            @yield('footer_note')<br>
                        @else
                            This is an automated message from SITE DocuDrive.<br>
                        @endif
                        Please do not reply directly to this email.<br>
                        For concerns, please contact the SITE Dean's Office.<br>
                        &copy; {{ now()->year }} St. Paul University Philippines &middot; Tuguegarao City, Cagayan
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
