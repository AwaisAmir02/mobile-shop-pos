@props([
    'integration',          // App\Enums\Integration
    'connected' => null,    // null: ask the integration about the signed-in shop
    'history' => false,     // the screen already holds records from before (a disconnect)
    'title',                // what the screen is for, as a heading
    'description',          // one or two sentences: what lands here and what it needs
    'points' => [],         // up to three short "what you get" lines
    'tabs' => [],           // the screen's own tab labels, for the preview
    'headers' => [],        // the screen's own column headings, for the preview
    'rows' => [],           // sample rows for the preview; a cell may be ['badge' => label, 'variant' => v]
])

{{--
    A screen that waits on an outside service (WhatsApp, an online store, a
    courier, Meta ads). Connected: the screen as it is (the slot). Never
    connected: the screen's own layout, blurred and inert, under a card that
    says what the screen is for and takes the user straight to the place that
    connects it. Connected once and since cut off, with records already here:
    the records stay, under a notice to reconnect, since hiding them would
    look like data loss.
--}}
@php
    $user = auth()->user();
    $connected ??= $user?->shop ? $integration->isConnected($user->shop) : false;
    $canConnect = $user !== null && $integration->connectableBy($user);
@endphp

@if ($connected)
    {{ $slot }}
@elseif ($history)
    <div class="mb-5 flex flex-col gap-3 rounded-2xl border border-warning/25 bg-warning-soft px-4 py-3.5 sm:flex-row sm:items-center sm:justify-between" role="status" data-connect-notice="{{ $integration->value }}">
        <div class="flex items-start gap-3">
            <svg class="mt-0.5 h-5 w-5 shrink-0 text-warning" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" /></svg>
            <div class="text-sm">
                <p class="font-semibold text-ink">{{ ucfirst($integration->label()) }} isn’t connected any more</p>
                <p class="mt-0.5 text-ink-muted">What’s already here stays. Nothing new comes in until it’s connected again{{ $canConnect ? '.' : ': ask the shop owner to reconnect it.' }}</p>
            </div>
        </div>
        @if ($canConnect)
            <x-ui.button href="{{ $integration->connectUrl() }}" wire:navigate size="sm" class="shrink-0">Reconnect</x-ui.button>
        @endif
    </div>
    {{ $slot }}
@else
    <section class="relative isolate grid min-h-[32rem] grid-cols-[minmax(0,1fr)] overflow-hidden rounded-2xl" aria-labelledby="connect-first-{{ $integration->value }}" data-connect-first="{{ $integration->value }}">
        {{-- The screen's own layout with sample rows: blurred, inert and hidden from screen readers. --}}
        {{-- Its own layer under the wash and the card: blur and opacity would otherwise lift it over the card. --}}
        <div class="pointer-events-none relative z-0 col-start-1 row-start-1 min-w-0 select-none overflow-hidden blur-[3px] saturate-50 opacity-70" aria-hidden="true" inert data-connect-preview>
            @if (count($tabs))
                <div class="mb-5 inline-flex gap-1 rounded-full border border-line bg-surface-sunken/60 p-1">
                    @foreach ($tabs as $tab)
                        <span @class(['rounded-full px-4 py-1.5 text-sm font-semibold', 'bg-surface text-ink shadow-soft ring-1 ring-line' => $loop->first, 'text-ink-faint' => ! $loop->first])>{{ $tab }}</span>
                    @endforeach
                </div>
            @endif
            <div class="overflow-hidden rounded-2xl border border-line bg-surface shadow-soft">
                <table class="min-w-full divide-y divide-line">
                    <thead class="bg-surface-sunken/70">
                        <tr>
                            @foreach ($headers as $header)
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-[0.08em] text-ink-faint">{{ $header }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($rows as $row)
                            <tr>
                                @foreach ($row as $cell)
                                    <td @class(['whitespace-nowrap px-4 py-3.5 text-sm', 'font-semibold text-ink' => $loop->first, 'text-ink-muted' => ! $loop->first])>
                                        @if (is_array($cell))
                                            <x-ui.badge :variant="$cell['variant'] ?? 'neutral'">{{ $cell['badge'] }}</x-ui.badge>
                                        @else
                                            {{ $cell }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        {{-- A wash so the card reads first, fading towards the bottom where the preview ends. --}}
        <div class="pointer-events-none relative z-10 col-start-1 row-start-1 bg-gradient-to-b from-page/20 via-page/50 to-page/90" aria-hidden="true"></div>

        <div class="relative z-20 col-start-1 row-start-1 flex min-w-0 items-center justify-center px-3 py-10 sm:px-4">
            <div class="w-full max-w-md rounded-2xl border border-line bg-surface p-6 text-center shadow-[0_24px_48px_-12px_rgb(var(--shadow)/0.25)] sm:p-8">
                <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-primary-soft text-primary">
                    @switch($integration)
                        @case(\App\Enums\Integration::WhatsApp)
                            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3.5 20.5l1.3-4.1A8.5 8.5 0 1112 20.5a8.4 8.4 0 01-4.1-1.1L3.5 20.5z" /><path d="M9 9.5c.3 1.6 1.9 3.3 3.6 3.8l1.1-1.1 1.8.8c-.2 1-.9 1.6-2 1.6A5.5 5.5 0 018 9.6c0-1.1.6-1.8 1.6-2l.8 1.8L9 9.5z" /></svg>
                            @break
                        @case(\App\Enums\Integration::OnlineStore)
                            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3.5 9.5L5 4.5h14l1.5 5" /><path d="M3.5 9.5a2.8 2.8 0 005.5 0 2.8 2.8 0 006 0 2.8 2.8 0 005.5 0" /><path d="M5 12v7.5h14V12" /><path d="M10 19.5v-4.5h4v4.5" /></svg>
                            @break
                        @case(\App\Enums\Integration::Daraz)
                            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5.5 8.5h13l1 11.5h-15z" /><path d="M8.5 8.5V7a3.5 3.5 0 017 0v1.5" /><path d="M12 12v4.5m-2-2l2 2 2-2" /></svg>
                            @break
                        @case(\App\Enums\Integration::Couriers)
                            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 6.5h11v9h-11z" /><path d="M13.5 9.5h4l3 3v3h-7" /><circle cx="6.5" cy="17.5" r="1.8" /><circle cx="17" cy="17.5" r="1.8" /></svg>
                            @break
                        @default
                            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 10v4h3l6 4.5v-13L7 10H4z" /><path d="M16.5 9a4 4 0 010 6" /><path d="M19 6.5a7.5 7.5 0 010 11" /></svg>
                    @endswitch
                </div>

                <p class="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-[0.08em] text-ink-faint">
                    <span class="h-1.5 w-1.5 rounded-full bg-sale" aria-hidden="true"></span>
                    Not connected yet
                </p>
                <h2 id="connect-first-{{ $integration->value }}" class="mt-2 text-lg font-bold tracking-tight text-ink">{{ $title }}</h2>
                <p class="mt-2 text-sm leading-6 text-ink-muted">{{ $description }}</p>

                @if (count($points))
                    <ul class="mx-auto mt-4 max-w-sm space-y-2 text-left text-sm text-ink-muted">
                        @foreach ($points as $point)
                            <li class="flex gap-2.5">
                                <svg class="mt-0.5 h-4 w-4 shrink-0 text-success" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clip-rule="evenodd" /></svg>
                                <span>{{ $point }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($canConnect)
                    <div class="mt-6">
                        <x-ui.button href="{{ $integration->connectUrl() }}" wire:navigate class="w-full justify-center sm:w-auto" data-connect-action>{{ $integration->connectLabel() }}</x-ui.button>
                        <p class="mt-2 text-xs text-ink-faint">Opens {{ $integration->settingsPath() }}</p>
                    </div>
                @else
                    <p class="mt-6 rounded-xl bg-surface-sunken px-4 py-3 text-sm text-ink-muted" data-connect-ask>
                        Ask the shop owner, or whoever manages Settings, to connect {{ $integration->label() }}.
                    </p>
                @endif
            </div>
        </div>
    </section>
@endif
