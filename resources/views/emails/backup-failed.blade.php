@extends('emails.layout')

@section('eyebrow', 'Backups')
@section('heading', $reason === 'stale' ? 'No successful backup recently' : 'Backup failed')
@section('preheader', $reason === 'stale' ? 'No backup has completed in the last '.config('backup.stale_after_hours').' hours.' : 'The '.$run->trigger.' backup did not complete.')

@section('body')
    @if ($reason === 'stale')
        <p style="margin:0 0 16px;">No backup has completed in the last {{ config('backup.stale_after_hours') }} hours. The scheduled job may have stopped: check that the cPanel cron for <code>schedule:run</code> is still active.</p>
    @else
        <p style="margin:0 0 16px;">The {{ $run->trigger }} backup started at {{ $run->started_at?->timezone('Asia/Karachi')->format('d M Y, h:i A') }} PKT did not complete.</p>
        @if (filled($run->error))
            <x-email.note tone="danger">{{ $run->error }}</x-email.note>
        @endif
    @endif
    <x-email.details>
        <x-email.row label="Last success">{{ $lastSuccess?->finished_at?->timezone('Asia/Karachi')->format('d M Y, h:i A').' PKT' ?? 'never' }}</x-email.row>
    </x-email.details>
@endsection

@section('action', 'Open Backups')
@section('action_url', route('admin.backups'))
@section('footer', 'Sent to the backup alert inbox (BACKUP_ALERT_EMAIL).')
