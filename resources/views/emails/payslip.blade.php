@extends('emails.shop-layout')

@section('heading', 'Your payslip for '.$payslip->period->format('F Y'))

@section('body')
    <p style="margin:0 0 12px;">Assalam o Alaikum {{ $payslip->employee_name }},</p>
    <p style="margin:0 0 12px;">Your payslip for {{ $payslip->period->format('F Y') }} is attached.</p>
    <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 12px;font-size:14px;">
        <tr><td style="padding:2px 16px 2px 0;color:#64748b;">Net pay</td><td style="padding:2px 0;font-weight:bold;color:#0f172a;">Rs {{ number_format((float) $payslip->net_pay, 2) }}</td></tr>
        @if ($payslip->paid_on)
            <tr><td style="padding:2px 16px 2px 0;color:#64748b;">Paid on</td><td style="padding:2px 0;">{{ $payslip->paid_on->format('d M Y') }}</td></tr>
        @endif
        <tr><td style="padding:2px 16px 2px 0;color:#64748b;">Payslip</td><td style="padding:2px 0;">{{ $payslip->number() }}</td></tr>
    </table>
    @if ($canReply)
        <p style="margin:0;">Questions about it? Just reply to this email to reach {{ $shopName }}.</p>
    @endif
@endsection
