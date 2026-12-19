@extends('emails.layout')

@section('eyebrow', 'New signup')
@section('heading', $shop->name)
@section('preheader', $owner->name.' signed up '.$shop->name.($plan ? ' on '.$plan->name : '').'.')

@section('body')
    <x-email.details>
        <x-email.row label="Shop">{{ $shop->name }}</x-email.row>
        <x-email.row label="Owner">{{ $owner->name }}</x-email.row>
        @if ($owner->email)
            <x-email.row label="Email">{{ $owner->email }}</x-email.row>
        @endif
        @if ($owner->phone ?? $shop->phone)
            <x-email.row label="Phone">{{ $owner->phone ?? $shop->phone }}</x-email.row>
        @endif
        <x-email.row label="Plan">{{ $plan?->name ?? 'None' }}</x-email.row>
        @if ($shop->trial_ends_at)
            <x-email.row label="Trial ends">{{ $shop->trial_ends_at->timezone('Asia/Karachi')->format('d M Y') }}</x-email.row>
        @endif
        <x-email.row label="Signed up">{{ $shop->created_at?->timezone('Asia/Karachi')->format('d M Y, h:i A') }} PKT</x-email.row>
    </x-email.details>
@endsection

@section('action', 'Open the shop')
@section('action_url', route('admin.shops.show', $shop))
@section('footer', 'Sent to the platform inbox (SIGNUP_ALERT_EMAIL).')
