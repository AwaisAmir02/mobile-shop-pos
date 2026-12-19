@extends('emails.layout')

@section('heading', 'Your shop is ready')

@section('body')
    <p style="margin:0 0 12px;">Hi {{ $owner->name }}, {{ config('branding.name') }} has set up <strong>{{ $shop->name }}</strong> for you. Sign in with:</p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;line-height:21px;border-collapse:collapse;margin:0 0 12px;">
        <tr><td style="padding:2px 12px 2px 0;color:#64748b;width:90px;">Login</td><td><strong>{{ $loginWith }}</strong></td></tr>
        <tr><td style="padding:2px 12px 2px 0;color:#64748b;">Password</td><td><strong style="font-family:monospace;">{{ $password }}</strong></td></tr>
        @if ($plan)
            <tr><td style="padding:2px 12px 2px 0;color:#64748b;">Plan</td><td>{{ $plan->name }}</td></tr>
        @endif
        @if ($shop->trial_ends_at && $shop->trial_ends_at->isFuture())
            <tr><td style="padding:2px 12px 2px 0;color:#64748b;">Free until</td><td>{{ $shop->trial_ends_at->timezone('Asia/Karachi')->format('d M Y') }}</td></tr>
        @endif
    </table>
    <p style="margin:0;">Please change this password after you sign in (your name, top right, then Profile). If you didn’t expect this email, you can ignore it.</p>
@endsection

@section('action', 'Sign in')
@section('action_url', route('login'))
