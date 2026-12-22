{{-- A retainer's hours: this month's use, months over their allowance waiting for a decision, and what was decided. $months is Retainers::months(). --}}
@php($month = $retainer->status !== \App\Enums\RetainerStatus::Ended ? end($months) : false)
@if ($month && ! ($month['finished'] && $month['over'] > 0 && ! $month['extra']))
    @php($whole = $month['included'] + $month['carried'])
    <div class="mt-3" data-retainer-hours>
        <p class="flex flex-wrap justify-between gap-x-3 text-sm text-ink-muted">
            <span><span class="font-semibold text-ink">{{ \Carbon\CarbonImmutable::parse($month['period'].'-01')->format('M Y') }}:</span> {{ \App\Actions\Timesheets::format($month['used']) }} of {{ \App\Actions\Timesheets::format($whole) }} hours used{{ $month['carried'] > 0 ? ' ('.\App\Actions\Timesheets::format($month['carried']).' carried over)' : '' }} · {{ $month['over'] > 0 ? \App\Actions\Timesheets::format($month['over']).' over' : \App\Actions\Timesheets::format($month['left']).' left' }}</span>
            <a href="{{ route('timesheets.index', ['project' => 'r'.$retainer->id]) }}" wire:navigate class="font-semibold text-link hover:underline">Timesheets</a>
        </p>
        <span class="mt-2 block h-2 overflow-hidden rounded-full bg-surface-sunken" aria-hidden="true"><span class="block h-full rounded-full {{ $month['over'] > 0 ? 'bg-danger-solid' : 'bg-success' }}" style="width: {{ $whole > 0 ? min(100, round($month['used'] / $whole * 100)) : 0 }}%"></span></span>
    </div>
@endif

@php($waiting = array_filter($months, fn (array $m) => $m['finished'] && $m['over'] > 0 && $m['extra'] === null))
@php($coming = $waiting !== [] || $retainer->extras->isNotEmpty() ? \App\Actions\Retainers::hasNextBill($retainer) : true)
@if ($waiting !== [] || $retainer->extras->isNotEmpty())
    <ul class="mt-3 space-y-2 text-sm" data-retainer-extras>
        @foreach ($waiting as $m)
            <li wire:key="over-{{ $retainer->id }}-{{ $m['period'] }}" class="flex flex-wrap items-center justify-between gap-2">
                <span class="text-ink"><x-ui.badge variant="warning">To decide</x-ui.badge> {{ \Carbon\CarbonImmutable::parse($m['period'].'-01')->format('M Y') }}: {{ \App\Actions\Timesheets::format($m['over']) }} hours over ({{ \App\Actions\Timesheets::format($m['used']) }} used of {{ \App\Actions\Timesheets::format($m['included'] + $m['carried']) }})</span>
                <x-ui.button size="sm" variant="secondary" wire:click="openExtra({{ $retainer->id }}, '{{ $m['period'] }}')" data-decide-extra="{{ $m['period'] }}">Charge or not</x-ui.button>
            </li>
        @endforeach
        @foreach ($retainer->extras->take(6) as $extra)
            <li wire:key="extra-{{ $extra->id }}" class="flex flex-wrap items-center justify-between gap-2 text-ink-muted">
                @if ((float) $extra->hours > 0)
                    <span>{{ \Carbon\CarbonImmutable::parse($extra->period.'-01')->format('M Y') }}: {{ \App\Actions\Timesheets::format($extra->hours) }} extra hours at {{ $retainer->money($extra->rate) }}, {{ $retainer->money($extra->amount()) }}{{ $extra->sale_id === null ? ($coming ? ', on the next invoice' : ', not billed yet') : '' }}</span>
                @else
                    <span>{{ \Carbon\CarbonImmutable::parse($extra->period.'-01')->format('M Y') }}: {{ \App\Actions\Timesheets::format($extra->over_hours) }} hours over, not charged</span>
                @endif
                @if ($extra->sale)
                    <a href="{{ route('sales.show', $extra->sale) }}" class="font-semibold text-link">{{ $extra->sale->invoiceNumber() }}</a>
                @else
                    <x-ui.button size="sm" variant="ghost" wire:click="undoExtra({{ $extra->id }})">Undo</x-ui.button>
                @endif
            </li>
        @endforeach
        @if (! $coming && $retainer->extras->contains(fn ($extra) => $extra->sale_id === null && (float) $extra->hours > 0))
            <li class="flex justify-end"><x-ui.button size="sm" wire:click="billExtras({{ $retainer->id }})" confirm="Bill the approved extra hours on an invoice of their own?" data-bill-extras="{{ $retainer->id }}">Bill extra hours</x-ui.button></li>
        @endif
    </ul>
@endif

@if ($profit !== null && ($profit['billed'] > 0 || $profit['cost'] > 0))
    <p class="mt-3 text-sm text-ink-muted" data-retainer-profit><span class="font-semibold text-ink">Profit so far:</span> <span class="{{ $profit['profit'] < 0 ? 'text-danger' : 'text-ink' }}">Rs {{ number_format($profit['profit'], 2) }}</span> · billed Rs {{ number_format($profit['billed'] + $profit['exchange'], 2) }}, staff time Rs {{ number_format($profit['labour'], 2) }} ({{ \App\Actions\Timesheets::format($profit['hours']) }} h){{ $profit['expenses'] > 0 ? ', expenses Rs '.number_format($profit['expenses'], 2) : '' }}</p>
@endif
