{{--
    HisabOKitab's own mail: to a shop owner (login details, billing, renewal,
    low stock), to someone signing up or resetting a password, or to the
    platform inbox. Always HisabOKitab's logo, whatever the shop's Branding:
    these come from HisabOKitab, not from the shop. A mail a shop sends to its
    own people uses emails/shop-layout instead.
--}}
@include('emails.partials.frame', [
    'logo' => \App\Support\EmailBrand::platformLogo(),
    'logoAlt' => config('branding.name'),
    'logoMark' => 'data-platform-logo',
    'headerName' => null,
    'eyebrow' => null,
    'stripe' => true,
    'footerLine' => 'You’re receiving this because you own a shop on '.config('branding.name').'.',
    'brandLine' => e(config('branding.name')).' · '.e(config('branding.tagline')).' · <a href="https://'.e(config('branding.domain')).'" style="color:#64748b;text-decoration:underline;">'.e(config('branding.domain')).'</a>',
])
