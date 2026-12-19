{{-- A tinted panel of label / value rows in an email; fill it with <x-email.row>. --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f6f8fb" style="margin:4px 0 16px;background-color:#f6f8fb;border:1px solid #e6ebf2;border-radius:10px;border-collapse:separate;" data-email-details>
    <tr><td style="padding:8px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:14px;line-height:21px;">
            {{ $slot }}
        </table>
    </td></tr>
</table>
