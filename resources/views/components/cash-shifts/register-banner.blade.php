@use('App\Actions\CashShifts')
@use('App\Enums\RetailTool')
@use('App\Models\CashShift')
@use('App\Services\Billing\Entitlements')
{{-- The register's line about the cashier's shift (App\Actions\CashShifts): open since when, or asked for and not open.
     Shown only to a shop that uses shifts, so a shop that never opens one sees nothing. --}}
@php
    $user = auth()->user();
    $shop = $user->shop;
    $usesShifts = $shop?->usesTool(RetailTool::CashShifts) ?? false;
    $open = $usesShifts ? CashShifts::openFor($user) : null;
    $required = $usesShifts && CashShifts::required($shop);
    $everUsed = $usesShifts && ! $required && $open === null && CashShift::query()->exists();
@endphp

@if ($open)
    <p {{ $attributes->class('mb-4 text-sm text-ink-muted') }} data-register-shift="open">
        Shift {{ $open->number() }} open since {{ $open->opened_at->timezone(Entitlements::TIMEZONE)->format('h:i A') }} ·
        <a href="{{ route('cash-shifts.index') }}" wire:navigate class="font-semibold text-link hover:underline">My Shift</a>
    </p>
@elseif ($required || $everUsed)
    <div {{ $attributes->class([
        'mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-3 text-sm',
        'border-warning/20 bg-warning-soft text-ink' => $required,
        'border-line bg-surface text-ink-muted' => ! $required,
    ]) }} data-register-shift="{{ $required ? 'required' : 'closed' }}">
        <span>{{ $required ? 'Open your shift before you sell.' : 'You have no shift open.' }}</span>
        <a href="{{ route('cash-shifts.index') }}" wire:navigate class="font-semibold text-link hover:underline">Open shift</a>
    </div>
@endif
@error('shift')
    <p class="mb-4 text-sm font-semibold text-danger" data-shift-error>{{ $message }}</p>
@enderror
