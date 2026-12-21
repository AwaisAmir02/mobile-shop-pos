@extends('shipper-portal.layout')
@section('title', 'Account')
@php($field = 'mt-1.5 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
@section('content')
    <div class="grid items-start gap-4 sm:grid-cols-2">
        <section class="rounded-2xl border border-line bg-surface p-5 shadow-soft">
            <h2 class="font-bold text-ink">Change password</h2>
            <p class="mt-1 text-sm text-ink-muted">Signed in as {{ $login->name }}, {{ $login->login }}</p>
            <form method="POST" action="{{ route('shipper.password', $code) }}" class="mt-4 space-y-3">
                @csrf
                @foreach (['current' => ['Password now', 'current-password'], 'password' => ['New password', 'new-password'], 'password_confirmation' => ['New password again', 'new-password']] as $name => [$label, $complete])
                    <label class="block text-sm font-medium text-ink-muted">{{ $label }}<input type="password" name="{{ $name }}" autocomplete="{{ $complete }}" required class="{{ $field }}"></label>
                    @error($name)<p class="text-sm text-danger">{{ $message }}</p>@enderror
                @endforeach
                <button type="submit" class="rounded-full border border-line-strong bg-surface px-5 py-2.5 text-sm font-semibold text-ink hover:border-link">Change Password</button>
            </form>
        </section>
        @if ($api)
            <section class="rounded-2xl border border-line bg-surface p-5 shadow-soft" data-api-keys>
                <h2 class="font-bold text-ink">Book from your own system</h2>
                <p class="mt-1 text-sm text-ink-muted">An API key lets your website or software book parcels here. If you sell on HisabOKitab, paste it under Settings › Integrations › Couriers. <a href="{{ route('developers.courier-api') }}" target="_blank" rel="noopener" class="font-semibold text-link">Developer guide</a></p>
                @if (session('token'))
                    <div class="mt-3 rounded-xl border border-warning/20 bg-warning-soft p-3 text-sm" data-new-key><p class="font-semibold text-warning">Copy it now. It isn't shown again.</p><code class="mt-1 block break-all text-ink">{{ session('token') }}</code></div>
                @endif
                <ul class="mt-3 divide-y divide-line text-sm">
                    @foreach ($tokens as $token)
                        <li class="flex items-center justify-between gap-3 py-2.5"><span class="min-w-0"><span class="font-semibold text-ink">{{ $token->name }}</span><span class="block text-xs text-ink-faint">{{ $token->token_prefix }}…, {{ $token->last_used_at ? 'last used '.$token->last_used_at->diffForHumans() : 'not used yet' }}</span></span>
                            <form method="POST" action="{{ route('shipper.token.revoke', [$code, $token->id]) }}" onsubmit="return confirm('Turn off this key? Whatever uses it stops working.')">@csrf<button type="submit" class="font-semibold text-danger">Turn off</button></form></li>
                    @endforeach
                </ul>
                <form method="POST" action="{{ route('shipper.token.create', $code) }}" class="mt-3 flex flex-wrap items-end gap-3">
                    @csrf
                    <label class="min-w-0 flex-1 text-sm font-medium text-ink-muted">What is it for?<input type="text" name="tokenName" maxlength="60" placeholder="My website" class="{{ $field }}"></label>
                    <button type="submit" class="rounded-full border border-line-strong bg-surface px-5 py-2.5 text-sm font-semibold text-ink hover:border-link">Make Key</button>
                    @error('tokenName')<p class="basis-full text-sm text-danger">{{ $message }}</p>@enderror
                </form>
            </section>
        @endif
    </div>
@endsection
