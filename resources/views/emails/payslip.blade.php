@extends('emails.shop-layout')

@section('heading', 'Your payslip for '.$payslip->period->format('F Y'))
@section('preheader', 'Net pay Rs '.number_format((float) $payslip->net_pay, 2).'. Your payslip is attached.')

@section('body')
    <p style="margin:0 0 12px;">Assalam o Alaikum {{ $payslip->employee_name }},</p>
    <p style="margin:0 0 16px;">Your payslip for {{ $payslip->period->format('F Y') }} is attached.</p>
    <x-email.details>
        <x-email.row label="Net pay">Rs {{ number_format((float) $payslip->net_pay, 2) }}</x-email.row>
        @if ($payslip->paid_on)
            <x-email.row label="Paid on">{{ $payslip->paid_on->format('d M Y') }}</x-email.row>
        @endif
        <x-email.row label="Payslip">{{ $payslip->number() }}</x-email.row>
    </x-email.details>
    @if ($canReply)
        <p style="margin:0;">Questions about it? Just reply to this email to reach {{ $shopName }}.</p>
    @endif
@endsection
