@extends('emails.layout')

@section('eyebrow', 'Security')
@section('heading', 'Reset your password')
@section('preheader', 'Choose a new password. The link works for '.$minutes.' minutes.')

@section('body')
    <p style="margin:0 0 16px;">Someone asked to reset the password for this email address. Press the button to choose a new one. The link works for {{ $minutes }} minutes.</p>
    <p style="margin:0;font-size:14px;color:#64748b;">If you didn’t ask for this, you can ignore this email: your password stays the same.</p>
@endsection

@section('action', 'Choose a new password')
@section('action_url', $url)
@section('action_note')
    Button not working? Paste this link into your browser:<br><a href="{{ $url }}" style="color:#0033a9;word-break:break-all;">{{ $url }}</a>
@endsection
@section('footer', 'Sent because a password reset was asked for on '.config('branding.name').'.')
