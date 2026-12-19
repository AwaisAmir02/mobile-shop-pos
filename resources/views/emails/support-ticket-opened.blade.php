@extends('emails.layout')

@section('eyebrow', 'Support')
@section('heading', 'New support ticket '.$ticket->number())
@section('preheader', ($ticket->shop?->name ?? 'A shop').': '.\Illuminate\Support\Str::limit((string) $firstMessage?->body, 90))

@section('body')
    <p style="margin:0 0 16px;font-size:13px;color:#64748b;">{{ $ticket->created_at?->timezone('Asia/Karachi')->format('d M Y, h:i A') }} PKT</p>
    <x-email.details>
        <x-email.row label="Shop">{{ $ticket->shop?->name }}</x-email.row>
        <x-email.row label="From">{{ $ticket->user?->name ?? 'Removed user' }}{{ $ticket->user?->is_owner ? ' (owner)' : '' }} · {{ $ticket->user?->loginLabel() }}</x-email.row>
        <x-email.row label="Screen">{{ $ticket->screenLabel() ?? 'Not linked to a screen' }}@if ($ticket->screen_url) <span style="font-weight:400;color:#64748b;">({{ $ticket->screen_url }})</span>@endif</x-email.row>
        @if ($ticket->device)
            <x-email.row label="Device"><span style="font-weight:400;">{{ $ticket->device }}</span></x-email.row>
        @endif
    </x-email.details>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;">
        <tr><td style="padding:14px 16px;border:1px solid #e6ebf2;border-radius:10px;font-size:14px;line-height:22px;color:#0f172a;white-space:pre-line;">{{ $firstMessage?->body }}</td></tr>
    </table>

    @if ($firstMessage && $firstMessage->attachments->isNotEmpty())
        <p style="margin:0;font-size:13px;color:#64748b;">{{ $firstMessage->attachments->count() }} {{ Str::plural('photo', $firstMessage->attachments->count()) }} attached — open the ticket to see {{ $firstMessage->attachments->count() === 1 ? 'it' : 'them' }}.</p>
    @endif
@endsection

@section('action', 'Open the ticket')
@section('action_url', route('admin.support.show', $ticket))
@section('footer', 'Sent to the support inbox (SUPPORT_ALERT_EMAIL).')
