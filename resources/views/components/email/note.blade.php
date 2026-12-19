@props(['tone' => 'info'])
{{-- A tinted note in an email: danger for a reason something failed, info for anything to keep in mind. --}}
@php
    [$bg, $border, $ink] = match ($tone) {
        'danger' => ['#fef2f2', '#fecaca', '#991b1b'],
        'warning' => ['#fff7ed', '#fed7aa', '#9a3412'],
        default => ['#f0f3fa', '#d9e0f2', '#012d8e'],
    };
@endphp
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:4px 0 16px;">
    <tr><td bgcolor="{{ $bg }}" style="padding:12px 16px;background-color:{{ $bg }};border-left:4px solid {{ $border }};border-radius:6px;font-size:14px;line-height:21px;color:{{ $ink }};">{{ $slot }}</td></tr>
</table>
