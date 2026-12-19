{{--
    Mail a shop sends to its own people (staff, customers), not the
    HisabOKitab-to-owner layout in emails/layout. With Branding on and a logo
    saved, the shop's logo and display name head it; otherwise HisabOKitab's
    logo does, with the shop's plain name over the heading, so an unbranded
    shop never looks like it has a logo of its own. HisabOKitab is only the
    footer line either way. Expects $shopName and $logo (null, or the shop's
    logo from App\Support\EmailBrand::shopLogo).
--}}
@include('emails.partials.frame', [
    'logo' => $logo ?? \App\Support\EmailBrand::platformLogo(),
    'logoAlt' => $logo ? $shopName : config('branding.name'),
    'logoMark' => $logo ? 'data-shop-logo' : 'data-platform-logo',
    'headerName' => $logo ? $shopName : null,
    'eyebrow' => $logo ? null : $shopName,
    'stripe' => ! $logo,
    'footerLine' => 'Sent for '.$shopName.' by '.config('branding.name').'.',
    'brandLine' => e(config('branding.powered_by')),
])
