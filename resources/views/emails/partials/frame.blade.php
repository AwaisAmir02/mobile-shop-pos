{{--
    The one frame every email shares; emails/layout (HisabOKitab to an owner
    or to the platform inbox) and emails/shop-layout (a shop to its own people)
    only decide what goes in the header and the footer. Email-client rules:
    tables for layout, inline styles, bgcolor beside background, no web fonts,
    nothing that needs CSS support beyond the one optional media query.

    Expects:
      $logo        null, or ['data', 'mime', 'uri'] (App\Support\EmailBrand)
      $logoAlt     the logo's alt text
      $logoMark    data attribute naming whose logo it is (data-shop-logo / data-platform-logo)
      $headerName  null, or a name set in bold beside the logo (a branded shop's name)
      $eyebrow     null, or the small label over the heading when no section sets one
      $footerLine  the "why you got this" line when the mail sets no footer section
      $brandLine   the last line: HisabOKitab's own, or "Powered by"
      $stripe      true: HisabOKitab's navy and orange; false: a neutral line, for a shop with its own logo
--}}
@php
    $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
    $logoSrc = $logo ? (isset($message) ? $message->embedData($logo['data'], 'logo', $logo['mime']) : $logo['uri']) : null;
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>@yield('heading')</title>
    <style>
        @media only screen and (max-width: 600px) {
            .hk-pad { padding-left: 24px !important; padding-right: 24px !important; }
            .hk-outer { padding: 16px 8px !important; }
            .hk-h1 { font-size: 20px !important; line-height: 28px !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#eef1f6;-webkit-text-size-adjust:100%;">
    @hasSection('preheader')
        <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">@yield('preheader')</div>
    @endif
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#eef1f6" style="background-color:#eef1f6;">
        <tr>
            <td align="center" class="hk-outer" style="padding:36px 16px;">
                <!--[if mso]><table role="presentation" width="560" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="max-width:560px;background-color:#ffffff;border:1px solid #dfe5ee;border-radius:14px;border-collapse:separate;overflow:hidden;" data-email-card>
                    {{-- Brand stripe: navy with an orange tail, the two colours of HisabOKitab's logo.
                         A shop with its own logo has no colours on file, so it gets a neutral line. --}}
                    <tr>
                        <td style="padding:0;font-size:0;line-height:0;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    @if ($stripe)
                                        <td width="78%" height="5" bgcolor="#0033a9" style="background-color:#0033a9;height:5px;font-size:0;line-height:0;" data-brand-stripe>&nbsp;</td>
                                        <td width="22%" height="5" bgcolor="#fe6402" style="background-color:#fe6402;height:5px;font-size:0;line-height:0;">&nbsp;</td>
                                    @else
                                        <td height="5" bgcolor="#334155" style="background-color:#334155;height:5px;font-size:0;line-height:0;">&nbsp;</td>
                                    @endif
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Header: whose mail this is. --}}
                    <tr>
                        <td class="hk-pad" style="padding:26px 40px 22px;border-bottom:1px solid #eef1f6;">
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    @if ($logoSrc)
                                        <td valign="middle" style="padding:0;">
                                            <img src="{{ $logoSrc }}" alt="{{ $logoAlt }}" height="48" style="display:block;height:48px;width:auto;max-width:220px;border:0;outline:none;text-decoration:none;" {{ $logoMark }}>
                                        </td>
                                    @endif
                                    @if ($headerName)
                                        <td valign="middle" style="padding:0 0 0 {{ $logoSrc ? '14px' : '0' }};font-family:{{ $font }};font-size:18px;line-height:24px;font-weight:700;color:#0f172a;" data-email-sender>{{ $headerName }}</td>
                                    @elseif (! $logoSrc)
                                        <td valign="middle" style="padding:0;font-family:{{ $font }};font-size:20px;line-height:26px;font-weight:800;color:#0033a9;">{{ $logoAlt }}</td>
                                    @endif
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Body --}}
                    <tr>
                        <td class="hk-pad" style="padding:32px 40px 36px;font-family:{{ $font }};font-size:15px;line-height:24px;color:#334155;">
                            @hasSection('eyebrow')
                                <p style="margin:0 0 6px;font-size:12px;line-height:16px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#d65002;">@yield('eyebrow')</p>
                            @elseif ($eyebrow)
                                <p style="margin:0 0 6px;font-size:12px;line-height:16px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#d65002;">{{ $eyebrow }}</p>
                            @endif
                            <h1 class="hk-h1" style="margin:0 0 16px;font-family:{{ $font }};font-size:22px;line-height:30px;font-weight:700;color:#0f172a;">@yield('heading')</h1>
                            @yield('body')
                            @hasSection('action')
                                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:28px 0 0;">
                                    <tr>
                                        <td bgcolor="#0033a9" style="background-color:#0033a9;border-radius:8px;">
                                            <a href="@yield('action_url')" style="display:inline-block;padding:13px 26px;font-family:{{ $font }};font-size:15px;line-height:20px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:8px;" data-email-action>@yield('action')</a>
                                        </td>
                                    </tr>
                                </table>
                                @hasSection('action_note')
                                    <p style="margin:16px 0 0;font-size:12px;line-height:18px;color:#64748b;">@yield('action_note')</p>
                                @endif
                            @endif
                        </td>
                    </tr>
                </table>

                {{-- Footer, outside the card. --}}
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">
                    <tr>
                        <td class="hk-pad" align="center" style="padding:22px 40px 8px;font-family:{{ $font }};font-size:12px;line-height:18px;color:#64748b;">
                            <p style="margin:0 0 6px;">@hasSection('footer')@yield('footer')@else{{ $footerLine }}@endif</p>
                            <p style="margin:0;color:#94a3b8;" data-email-brand-line>{!! $brandLine !!}</p>
                        </td>
                    </tr>
                </table>
                <!--[if mso]></td></tr></table><![endif]-->
            </td>
        </tr>
    </table>
</body>
</html>
