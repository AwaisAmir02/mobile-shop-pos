@extends('client-portal.layout')
@section('title', 'Account')
@php($field = 'mt-1.5 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
@section('content')
    <section class="max-w-md rounded-2xl border border-line bg-surface p-5 shadow-soft">
        <h2 class="font-bold text-ink">Change password</h2>
        <p class="mt-1 text-sm text-ink-muted">Signed in as {{ $login->name }}, {{ $login->login }}</p>
        <form method="POST" action="{{ route('client.password', $code) }}" class="mt-4 space-y-3">
            @csrf
            @foreach (['current' => ['Password now', 'current-password'], 'password' => ['New password', 'new-password'], 'password_confirmation' => ['New password again', 'new-password']] as $name => [$label, $complete])
                <label class="block text-sm font-medium text-ink-muted">{{ $label }}<input type="password" name="{{ $name }}" autocomplete="{{ $complete }}" required class="{{ $field }}"></label>
                @error($name)<p class="text-sm text-danger">{{ $message }}</p>@enderror
            @endforeach
            <button type="submit" class="rounded-full border border-line-strong bg-surface px-5 py-2.5 text-sm font-semibold text-ink hover:border-link">Change Password</button>
        </form>
    </section>
@endsection
