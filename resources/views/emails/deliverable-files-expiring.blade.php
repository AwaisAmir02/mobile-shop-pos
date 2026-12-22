@extends('emails.layout')

@section('eyebrow', 'Project files')
@section('heading', 'Download the files you still need')
@section('preheader', 'Files on closed projects at '.$shop->name.' will be removed soon.')

@section('body')
    <p style="margin:0 0 16px;">Files are kept for {{ config('deliverables.keep_months') }} months after a project closes. These projects at <strong style="color:#0f172a;">{{ $shop->name }}</strong> are close to that:</p>
    <x-email.details>
        @foreach ($projects as $project)
            <tr>
                <td style="padding:7px 12px 7px 18px;color:#0f172a;{{ $loop->first ? '' : 'border-top:1px solid #e6ebf2;' }}">{{ $project['name'] }}<br><span style="color:#64748b;">{{ $project['files'] }} {{ $project['files'] === 1 ? 'file' : 'files' }}</span></td>
                <td align="right" style="padding:7px 18px 7px 12px;white-space:nowrap;color:#b45309;font-weight:700;{{ $loop->first ? '' : 'border-top:1px solid #e6ebf2;' }}">{{ $project['on'] }}</td>
            </tr>
        @endforeach
    </x-email.details>
    <p style="margin:16px 0 0;">Open the project and download each file before its date. Links, versions and approvals stay on the project.</p>
@endsection

@section('action', 'View projects')
@section('action_url', route('projects.index'))
