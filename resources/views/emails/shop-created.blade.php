@extends('emails.layout')

@section('eyebrow', 'Welcome')
@section('heading', 'Your shop is ready')
@section('preheader', 'Your login for '.$shop->name.' is inside.')

@section('body')
    <p style="margin:0 0 16px;">Hi {{ $owner->name }}, {{ config('branding.name') }} has set up <strong style="color:#0f172a;">{{ $shop->name }}</strong> for you. Sign in with:</p>
    <x-email.details>
        <x-email.row label="Login">{{ $loginWith }}</x-email.row>
        <x-email.row label="Password"><span style="font-family:Consolas,Menlo,monospace;font-size:15px;letter-spacing:0.02em;">{{ $password }}</span></x-email.row>
        @if ($plan)
            <x-email.row label="Plan">{{ $plan->name }}</x-email.row>
        @endif
        @if ($shop->trial_ends_at && $shop->trial_ends_at->isFuture())
            <x-email.row label="Free until">{{ $shop->trial_ends_at->timezone('Asia/Karachi')->format('d M Y') }}</x-email.row>
        @endif
    </x-email.details>
    <x-email.note>Please change this password after you sign in: your name, top right, then Profile.</x-email.note>
    <p style="margin:0;color:#64748b;font-size:14px;">If you didn’t expect this email, you can ignore it.</p>
@endsection

@section('action', 'Sign in')
@section('action_url', route('login'))
