{{-- Email button plus a plain-link fallback. Expects $url and $label. --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 20px;">
    <tr>
        <td align="center">
            <a href="{{ $url }}" target="_blank" rel="noopener" style="display:inline-block; background-color:#0d5c3b; color:#ffffff; text-decoration:none; padding:12px 26px; border-radius:8px; font-size:15px; line-height:1.2; font-weight:500;">{{ $label }}</a>
        </td>
    </tr>
</table>
<p style="margin:0 0 14px; font-size:13px; line-height:1.6; color:#68766f;">If the button does not work, copy and paste this link into your browser:<br><a href="{{ $url }}" target="_blank" rel="noopener" style="color:#0d5c3b; word-break:break-all;">{{ $url }}</a></p>
