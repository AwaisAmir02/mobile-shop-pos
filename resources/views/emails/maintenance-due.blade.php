@extends('emails.layout')

@section('eyebrow', 'Maintenance')
@section('heading', 'Maintenance coming up')
@section('preheader', 'Machines at '.$shop->name.' are due for maintenance.')

@section('body')
    <p style="margin:0 0 16px;">These tasks on the machines at <strong style="color:#0f172a;">{{ $shop->name }}</strong> are due now or within a week:</p>
    <x-email.details>
        @foreach ($tasks as $task)
            <tr>
                <td style="padding:7px 12px 7px 18px;color:#0f172a;{{ $loop->first ? '' : 'border-top:1px solid #e6ebf2;' }}">{{ $task['task'] }}<br><span style="color:#64748b;">{{ $task['machine'] }}</span></td>
                <td align="right" style="padding:7px 18px 7px 12px;white-space:nowrap;font-weight:700;color:{{ $task['now'] ? '#b91c1c' : '#b45309' }};{{ $loop->first ? '' : 'border-top:1px solid #e6ebf2;' }}">{{ $task['when'] }}</td>
            </tr>
        @endforeach
    </x-email.details>
    <p style="margin:16px 0 0;">Start a job from each one under Maintenance when the work begins. You are told once for each; doing it starts the count again.</p>
@endsection

@section('action', 'Open Maintenance')
@section('action_url', route('maintenance.index'))
