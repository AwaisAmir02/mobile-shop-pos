{{--
    Layout for mail a shop sends to its own people (staff, customers), not the
    HisabOKitab-to-owner layout in emails/layout. The shop's name heads it,
    with its logo when the shop has Branding on; HisabOKitab is one line at
    the bottom. Expects $shopName and $logo (null, or bytes + data URI).
--}}
<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:16px;padding:32px;">
                    <tr>
                        <td style="font-size:15px;line-height:22px;color:#334155;">
                            @if ($logo)
                                <p style="margin:0 0 12px;"><img src="{{ isset($message) ? $message->embedData($logo['data'], 'logo', $logo['mime']) : $logo['uri'] }}" alt="{{ $shopName }}" style="max-height:48px;max-width:180px;" data-shop-logo></p>
                            @endif
                            <p style="margin:0 0 8px;font-size:14px;font-weight:bold;color:#0f172a;">{{ $shopName }}</p>
                            <h1 style="margin:0 0 16px;font-size:20px;color:#0f172a;">@yield('heading')</h1>
                            @yield('body')
                            <p style="margin:24px 0 0;font-size:12px;line-height:18px;color:#94a3b8;">Sent for {{ $shopName }} by {{ config('branding.name') }}.</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
