@extends('emails.layout')

@section('eyebrow', 'Billing')
@section('heading', 'Your subscription is ending soon')
@section('preheader', $daysLeft.' '.Str::plural('day', $daysLeft).' left on '.$shop->name.'. Pay now so nothing stops.')

@section('body')
    <p style="margin:0 0 16px;">Hi, your {{ $planName ? $planName.' plan' : 'subscription' }} for <strong style="color:#0f172a;">{{ $shop->name }}</strong> has {{ $daysLeft }} {{ Str::plural('day', $daysLeft) }} left.</p>
    <x-email.details>
        @if ($planName)
            <x-email.row label="Plan">{{ $planName }}</x-email.row>
        @endif
        <x-email.row label="Paid until">{{ $lastDay->format('d M Y') }}</x-email.row>
        <x-email.row label="Days left">{{ $daysLeft }}</x-email.row>
    </x-email.details>
    <x-email.note tone="warning">Pay now so nothing stops. Once the period ends unpaid, the shop is locked until the payment is confirmed.</x-email.note>
@endsection

@section('action', 'Pay now')
@section('action_url', route('billing.index'))
