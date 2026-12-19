@extends('emails.layout')

@section('eyebrow', 'Billing')
@section('heading', $confirmed ? 'Payment confirmed' : 'Payment not confirmed')
@section('preheader', $confirmed ? 'Your payment of Rs '.number_format((float) $payment->amount).' is confirmed.' : 'We couldn’t confirm your payment of Rs '.number_format((float) $payment->amount).'.')

@section('body')
    @if ($confirmed)
        <p style="margin:0 0 16px;">We’ve confirmed your payment. It’s active now. Thank you!</p>
    @else
        <p style="margin:0 0 16px;">We couldn’t confirm the payment you sent. Please check the details and submit it again.</p>
    @endif
    <x-email.details>
        <x-email.row label="Amount">Rs {{ number_format((float) $payment->amount) }}</x-email.row>
        <x-email.row label="Shop">{{ $payment->shop?->name }}</x-email.row>
        <x-email.row label="For">{{ $purpose }}</x-email.row>
    </x-email.details>
    @if (! $confirmed && filled($payment->rejection_reason))
        <x-email.note tone="danger">{{ $payment->rejection_reason }}</x-email.note>
    @endif
@endsection

@section('action', $confirmed ? 'View billing' : 'Submit again')
@section('action_url', route('billing.index'))
