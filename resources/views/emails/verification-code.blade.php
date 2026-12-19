@extends('emails.layout')

@section('eyebrow', 'Security')
@section('heading', 'Your verification code')
@section('preheader', $code.' is your code. It expires in '.$minutes.' minutes.')

@section('body')
    <p style="margin:0 0 16px;">Use this code to {{ $action }}. It expires in {{ $minutes }} minutes.</p>
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 20px;">
        <tr><td bgcolor="#f0f3fa" style="padding:14px 24px;background-color:#f0f3fa;border:1px solid #d9e0f2;border-radius:10px;font-family:Consolas,Menlo,monospace;font-size:32px;line-height:40px;font-weight:700;letter-spacing:8px;color:#0033a9;" data-verification-code>{{ $code }}</td></tr>
    </table>
    <p style="margin:0;font-size:14px;color:#64748b;">If you didn’t ask for this code, you can ignore this email. Never share this code with anyone, not even {{ config('branding.name') }} staff.</p>
@endsection

@section('footer', 'Sent because this email address was entered on '.config('branding.name').'.')
