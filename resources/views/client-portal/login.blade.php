@extends('client-portal.layout')
@section('title', 'Client sign in')
@php($field = 'mt-1.5 block w-full rounded-lg border-line-strong bg-surface py-2.5 text-base text-ink focus:border-link focus:ring-link')
@section('content')
    <section class="mx-auto max-w-md rounded-2xl border border-line bg-surface p-6 shadow-soft">
        <h1 class="text-xl font-extrabold text-ink">Client sign in</h1>
        <p class="mt-1 text-sm text-ink-muted">See your projects, approve work and open your invoices.</p>
        <form method="POST" action="{{ route('client.sign-in', $code) }}" class="mt-5 space-y-4">
            @csrf
            <label class="block text-sm font-medium text-ink-muted">Phone or email
                <input type="text" name="login" value="{{ old('login') }}" autocomplete="username" required autofocus class="{{ $field }}">
            </label>
            <label class="block text-sm font-medium text-ink-muted">Password
                <input type="password" name="password" autocomplete="current-password" required class="{{ $field }}">
            </label>
            @if ($errors->any())<p class="text-sm font-medium text-danger" role="alert">{{ $errors->first() }}</p>@endif
            <button type="submit" class="w-full rounded-full bg-sale px-6 py-3 text-base font-semibold text-sale-ink shadow-soft hover:bg-sale-hover">Sign In</button>
        </form>
        <p class="mt-4 text-xs text-ink-faint">No login, or forgot your password? Ask {{ $shop->invoiceDisplayName() }}{{ $shop->phone ? ' on '.$shop->phone : '' }}.</p>
    </section>
@endsection
