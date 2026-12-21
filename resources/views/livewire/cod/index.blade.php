<?php

use App\Actions\CodDeposits;
use App\Actions\Franchises;
use App\Actions\OwnerMoney;
use App\Actions\ParcelHubs;
use App\Actions\Payroll;
use App\Actions\ShipperPayouts;
use App\Enums\AdvanceType;
use App\Enums\ConsignmentStatus;
use App\Enums\CourierKey;
use App\Enums\ShipperBilling;
use App\Livewire\Concerns\ChoosesPaymentSource;
use App\Livewire\Concerns\MovesBranchCash;
use App\Livewire\Concerns\Toasts;
use App\Models\CodDeposit;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\CourierSetting;
use App\Models\Customer;
use App\Models\EmployeeAdvance;
use App\Models\ShipperAccount;
use App\Models\ShipperPayout;
use App\Models\ShopAccount;
use App\Models\WithholdingPayment;
use App\Support\BatchExpiry;
use App\Support\CourierNetwork;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** COD Cash (Courier group C3): what each rider still has to hand in, what each shipper is owed, and everything handed in and paid out. */
new #[Layout('layouts.app')] #[Title('COD Cash')] class extends Component
{
    use ChoosesPaymentSource, MovesBranchCash, Toasts, WithPagination;

    #[Url]
    public string $tab = 'riders';

    public ?int $riderId = null;
    /** @var list<string> */
    public array $parcels = [];
    public string $counted = '';
    public string $date = '';
    public string $note = '';

    /** CourierKey value of the partner paying in. */
    public string $partner = '';

    public string $advanceAction = 'repaid';
    public string $amount = '';

    public function mount(): void
    {
        $this->date = BatchExpiry::today();
        $this->show($this->tab);
    }

    public function show(string $tab): void
    {
        $this->tab = array_key_exists($tab, $this->tabs()) ? $tab : 'riders';
        $this->resetPage();
    }

    /** Shippers are paid by head office, so another branch of a network has no tab for it. @return array<string, string> */
    protected function tabs(): array
    {
        return array_filter([
            'riders' => 'With riders',
            'branches' => CourierNetwork::usedBy(Auth::user()->shop) ? 'Branch cash' : null,
            'shippers' => $this->atHeadOffice() ? 'Owed to shippers' : null,
            'deposits' => 'Handed in',
            'payouts' => $this->atHeadOffice() ? 'Paid out' : null,
        ]);
    }

    public function openTake(int $riderId): void
    {
        $rider = CourierRider::findOrFail($riderId);
        $this->riderId = $rider->id;
        $this->parcels = CodDeposits::outstanding($rider->shop_id)->where('courier_rider_id', $rider->id)->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->reset('counted', 'note');
        $this->date = BatchExpiry::today();
        // A franchise's COD can't stay as cash there.
        $this->paidFrom = Franchises::runningAt($rider->shop_id, $rider->homeBranchId()) === null ? 'cash' : (string) CourierNetwork::officeAccounts($rider->shop_id)->first()?->id;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cod-take');
    }

    public function take(): void
    {
        $rider = CourierRider::findOrFail($this->riderId);
        $deposit = $this->attempt(fn () => CodDeposits::take($rider, $this->parcels, ['counted' => $this->counted, 'date' => $this->date, 'note' => $this->note], $this->paidFromParts(), Auth::id()), 'cod-take');

        if ($deposit !== null) {
            $this->toastSuccess((float) $deposit->shortage > 0 ? 'Saved. '.$rider->name().' owes you Rs '.number_format((float) $deposit->shortage, 2).'.' : 'Cash handed in.');
        }
    }

    public function openPartner(string $courier): void
    {
        abort_unless($this->showsPartners(), 403);
        $courier = CourierKey::from($courier);
        $this->partner = $courier->value;
        $this->parcels = CodDeposits::owedBy(Auth::user()->shop_id, $courier)->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->reset('counted', 'note');
        $this->date = BatchExpiry::today();
        $this->paidFrom = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cod-partner');
    }

    public function takePartner(): void
    {
        $courier = CourierKey::from($this->partner);
        $deposit = $this->attempt(fn () => CodDeposits::fromPartner(Auth::user()->shop_id, $courier, $this->parcels, ['counted' => $this->counted, 'date' => $this->date, 'note' => $this->note], $this->paidFromParts(), Auth::id()), 'cod-partner');

        if ($deposit !== null) {
            $this->toastSuccess('Saved.'.((float) $deposit->partner_charges > 0 ? ' Their charges, Rs '.number_format((float) $deposit->partner_charges, 2).', are in your expenses.' : ''));
        }
    }

    public function openAdvance(int $riderId, string $action): void
    {
        $rider = CourierRider::findOrFail($riderId);
        $this->riderId = $rider->id;
        $this->advanceAction = $action === 'written_off' ? 'written_off' : 'repaid';
        $this->amount = (string) (0 + ($rider->employee?->advanceBalance() ?? 0));
        $this->reset('note');
        $this->date = BatchExpiry::today();
        $this->paidFrom = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cod-advance');
    }

    public function saveAdvance(): void
    {
        // Writing money off is the owner's call, not whoever counts it.
        abort_if($this->advanceAction === 'written_off' && ! Auth::user()->is_owner, 403);
        $this->resetErrorBag();
        $this->validate(['amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.BatchExpiry::today()], 'note' => ['nullable', 'string', 'max:255']]);
        $employee = CourierRider::findOrFail($this->riderId)->employee;

        $row = $this->attempt(fn () => $this->advanceAction === 'written_off'
            ? Payroll::writeOffAdvance($employee, (float) $this->amount, $this->date, $this->note, Auth::id())
            : Payroll::recordAdvance($employee, AdvanceType::Repaid, (float) $this->amount, $this->date, $this->note, $this->paidFromParts()[1], Auth::id()), 'cod-advance');

        if ($row !== null) {
            $this->toastSuccess($this->advanceAction === 'written_off' ? 'Written off. It is in your expenses.' : 'Repayment saved.');
        }
    }

    public function cancelDeposit(int $id): void
    {
        $this->attempt(fn () => CodDeposits::cancel(CodDeposit::findOrFail($id), Auth::id()) ?? true);
    }

    public function openTax(): void
    {
        $this->amount = (string) (0 + ShipperPayouts::taxHeld(Auth::user()->shop_id));
        $this->reset('note');
        $this->date = BatchExpiry::today();
        $this->paidFrom = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cod-tax');
    }

    public function payTax(): void
    {
        abort_unless(CourierNetwork::atHeadOffice(Auth::user()->shop_id), 403);
        $this->resetErrorBag();
        $this->validate(['amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.BatchExpiry::today()], 'note' => ['nullable', 'string', 'max:255']]);
        [$method, $accountId] = $this->paidFromParts();

        if ($this->attempt(fn () => OwnerMoney::payOverWithheld(Auth::user()->shop, (float) $this->amount, $this->date, $method, $accountId, $this->note, Auth::id(), WithholdingPayment::KIND_COD), 'cod-tax') !== null) {
            $this->toastSuccess('Tax payment saved.');
        }
    }

    public function cancelTax(int $id): void
    {
        abort_unless(CourierNetwork::atHeadOffice(Auth::user()->shop_id), 403);
        $this->attempt(function () use ($id) {
            OwnerMoney::cancel(WithholdingPayment::where('kind', WithholdingPayment::KIND_COD)->findOrFail($id), Auth::id());

            return true;
        });
    }

    /** What the action returned, or null once its message is on the screen. */
    protected function attempt(\Closure $action, ?string $modal = null): mixed
    {
        $this->resetErrorBag();

        try {
            $result = $action();
        } catch (ValidationException $e) {
            if ($modal === null) {
                $this->toastError(collect($e->errors())->flatten()->first());
            } else {
                foreach ($e->errors() as $key => $messages) {
                    $this->addError(['advanceAmount' => 'amount'][$key] ?? $key, $messages[0]);
                }
            }

            return null;
        }

        if ($modal !== null) {
            $this->dispatch('close-modal', name: $modal);
        }

        return $result;
    }

    public function with(): array
    {
        $shopId = Auth::user()->shop_id;
        // A network's branch counts its own riders only (CourierRider is scoped to it).
        $held = CodDeposits::outstanding($shopId)->whereIn('courier_rider_id', CourierRider::query()->select('id'))->selectRaw('courier_rider_id, COUNT(*) as parcels, SUM(cod_amount) as cash, MIN(delivered_at) as since')->groupBy('courier_rider_id')->toBase()->get()->keyBy('courier_rider_id');
        $paid = ShipperPayouts::taxHeld($shopId);

        // The branch switcher may have moved off head office since the tab was opened.
        $this->tab = array_key_exists($this->tab, $this->tabs()) ? $this->tab : 'riders';

        return [
            'tabs' => $this->tabs(),
            'headOffice' => $this->atHeadOffice(),
            'network' => CourierNetwork::usedBy(Auth::user()->shop),
            'held' => $held,
            'heldTotal' => round((float) $held->sum('cash'), 2),
            'taxHeld' => $paid,
            'taxOn' => CourierSetting::of($shopId)->codTaxRate(),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
            'isOwner' => Auth::user()->is_owner,
        ] + match ($this->tab) {
            'shippers' => $this->shippers($shopId),
            'branches' => $this->branchCash($shopId),
            'deposits' => ['deposits' => CodDeposit::query()->with(['rider.employee', 'shopAccount'])->latest('id')->paginate(50)],
            'payouts' => ['payouts' => ShipperPayout::query()->with(['customer', 'shopAccount'])->latest('id')->paginate(50), 'taxPayments' => WithholdingPayment::query()->where('kind', WithholdingPayment::KIND_COD)->latest('id')->limit(10)->get()],
            default => $this->riders($held),
        };
    }

    /** What Leopards and PostEx owe: head office, and the branch they pay (Courier Setup). */
    protected function showsPartners(): bool
    {
        $shopId = Auth::user()->shop_id;

        return $this->atHeadOffice() || (CourierNetwork::takesPartnerCod($shopId) && $this->workingBranchId() === CourierNetwork::partnerCodBranchId($shopId));
    }

    /** Riders with cash on them or a shortage to settle first, then the working ones. */
    protected function riders($held): array
    {
        $riders = CourierRider::query()->with('employee')->get();
        $owes = EmployeeAdvance::query()->whereIn('employee_id', $riders->pluck('employee_id'))->get()->groupBy('employee_id')
            ->map(fn ($rows) => round($rows->sum(fn (EmployeeAdvance $row) => $row->type->sign() * (float) $row->amount), 2));

        return [
            'riders' => $riders->filter(fn (CourierRider $rider) => $rider->is_active || isset($held[$rider->id]) || ($owes[$rider->employee_id] ?? 0) > 0)
                ->sortBy(fn (CourierRider $rider) => [-(float) ($held[$rider->id]->cash ?? 0), mb_strtolower($rider->name())])->values(),
            'owes' => $owes,
            'partners' => ! $this->showsPartners() ? collect() : CodDeposits::outstanding(Auth::user()->shop_id)->whereNotNull('forwarded_to')->selectRaw('forwarded_to, COUNT(*) as parcels, SUM(cod_amount) as cash, MIN(delivered_at) as since')->groupBy('forwarded_to')->toBase()->get(),
            'partnerBranch' => $this->partner !== '' && CourierNetwork::usedBy(Auth::user()->shop) && ($to = CourierNetwork::partnerCodBranchId(Auth::user()->shop_id)) !== CourierNetwork::headOfficeId(Auth::user()->shop_id) ? ParcelHubs::branchName($to) : null,
            'fromPartner' => $this->partner !== '' ? CodDeposits::owedBy(Auth::user()->shop_id, CourierKey::from($this->partner))->orderBy('id')->get() : collect(),
            'rider' => $rider = $this->riderId ? $riders->firstWhere('id', $this->riderId) : null,
            'franchise' => $rider ? Franchises::runningAt($rider->shop_id, $rider->homeBranchId()) : null,
            'toHandIn' => $rider ? CodDeposits::outstanding($rider->shop_id)->where('courier_rider_id', $rider->id)->orderBy('id')->get() : collect(),
        ];
    }

    /** @return array<string, mixed> every shipper with cash held for them, in our hands or still with riders */
    protected function shippers(int $shopId): array
    {
        // Every branch's: shippers are owed by the whole company.
        $delivered = fn () => Consignment::withoutGlobalScopes()->where('consignments.shop_id', $shopId)->where('consignments.status', ConsignmentStatus::Delivered->value)->where('cod_amount', '>', 0)->whereNull('shipper_payout_id')->whereNotNull('customer_id');
        // Every shipper in one read, then a page of them: the total needs them all anyway.
        $rows = $delivered()->leftJoin('cod_deposits', fn ($join) => $join->on('cod_deposits.id', '=', 'consignments.cod_deposit_id')->where('cod_deposits.at_head_office', true))
            ->selectRaw('consignments.customer_id, SUM(cod_amount) as total, SUM(CASE WHEN cod_deposits.id IS NOT NULL THEN cod_amount ELSE 0 END) as ready, SUM(CASE WHEN cod_deposits.id IS NOT NULL THEN 1 ELSE 0 END) as parcels, MIN(delivered_at) as since')
            ->groupBy('consignments.customer_id')->orderByDesc('ready')->toBase()->get();
        $total = round((float) $rows->sum('total'), 2);
        $rows = new LengthAwarePaginator($rows->forPage($page = $this->getPage(), 50)->values(), $rows->count(), 50, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
        $customers = Customer::query()->whereIn('id', collect($rows->items())->pluck('customer_id'))->get()->keyBy('id');

        return [
            'shippers' => $rows, 'customers' => $customers,
            'monthly' => ShipperAccount::query()->whereIn('customer_id', $customers->keys())->where('billing', ShipperBilling::Monthly->value)->pluck('customer_id')->all(),
            'owedTotal' => $total,
        ];
    }
}; ?>

@php($selectClass = 'block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
@php($day = fn ($at) => $at ? \Carbon\Carbon::parse($at)->timezone('Asia/Karachi')->format('d M') : '')
<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Cash collected for shippers: from riders, and out to shippers">COD Cash</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap gap-2" role="tablist" data-cod-tabs>
        @foreach ($tabs as $key => $label)
            <button type="button" role="tab" wire:click="show('{{ $key }}')" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" @class(['rounded-lg px-3 py-1.5 text-sm font-semibold', 'bg-primary text-on-primary' => $tab === $key, 'bg-surface-sunken text-ink-muted hover:text-ink' => $tab !== $key])>{{ $label }}</button>
        @endforeach
    </div>

    @if ($tab === 'riders')
        @if ($riders->isEmpty())
            <x-ui.empty-state title="No riders yet" description="Add riders under Run Sheets. The cash they collect shows here until they hand it in." />
        @else
            <p class="mb-3 text-sm text-ink-muted">With riders now: <b class="tabular-nums text-ink" data-held-total>Rs {{ number_format($heldTotal, 2) }}</b></p>
            <x-ui.table :headers="['Rider', 'Cash to hand in', 'Owes from before', '']" data-cod-riders>
                @foreach ($riders as $row)
                    @php($cash = $held[$row->id] ?? null)
                    @php($debt = $owes[$row->employee_id] ?? 0)
                    <tr wire:key="cod-rider-{{ $row->id }}">
                        <td class="px-4 py-3 text-sm font-semibold text-ink">{{ $row->name() }}@unless ($row->is_active) <x-ui.badge>Off</x-ui.badge>@endunless</td>
                        <td class="px-4 py-3 text-sm tabular-nums text-ink">{{ $cash ? 'Rs '.number_format((float) $cash->cash, 2) : 'None' }}@if ($cash)<span class="block text-xs text-ink-faint">{{ $cash->parcels }} {{ (int) $cash->parcels === 1 ? 'parcel' : 'parcels' }}, since {{ $day($cash->since) }}</span>@endif</td>
                        <td class="px-4 py-3 text-sm tabular-nums {{ $debt > 0 ? 'font-semibold text-danger' : 'text-ink-faint' }}">{{ $debt > 0 ? 'Rs '.number_format($debt, 2) : 'Nothing' }}</td>
                        <td class="px-4 py-3 text-right text-sm">
                            @if ($cash)<x-ui.button size="sm" wire:click="openTake({{ $row->id }})">Take Cash</x-ui.button>@endif
                            @if ($debt > 0)
                                <x-ui.button size="sm" variant="ghost" wire:click="openAdvance({{ $row->id }}, 'repaid')">Repaid</x-ui.button>
                                @if ($isOwner)<x-ui.button size="sm" variant="ghost" wire:click="openAdvance({{ $row->id }}, 'written_off')">Write Off</x-ui.button>@endif
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif

        @if ($partners->isNotEmpty())
            <h2 class="mb-3 mt-6 text-base font-bold text-ink">With partner couriers</h2>
            <x-ui.table :headers="['Courier', 'COD they collected', '']" data-cod-partners>
                @foreach ($partners as $row)
                    <tr wire:key="cod-partner-{{ $row->forwarded_to }}">
                        <td class="px-4 py-3 text-sm font-semibold text-ink">{{ CourierKey::from($row->forwarded_to)->label() }}</td>
                        <td class="px-4 py-3 text-sm tabular-nums text-ink">Rs {{ number_format((float) $row->cash, 2) }}<span class="block text-xs text-ink-faint">{{ $row->parcels }} {{ (int) $row->parcels === 1 ? 'parcel' : 'parcels' }}, since {{ $day($row->since) }}</span></td>
                        <td class="px-4 py-3 text-right text-sm"><x-ui.button size="sm" wire:click="openPartner('{{ $row->forwarded_to }}')">They Paid Us</x-ui.button></td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @elseif ($tab === 'branches')
        @include('livewire.cod._branches')
    @elseif ($tab === 'shippers')
        @if ($shippers->isEmpty())
            <x-ui.empty-state title="Nobody is owed any COD" description="A shipper shows here once one of their COD parcels is delivered." />
        @else
            <p class="mb-3 text-sm text-ink-muted">Owed to shippers: <b class="tabular-nums text-ink">Rs {{ number_format($owedTotal, 2) }}</b>, before your charges{{ $taxOn !== null ? ' and tax' : '' }}. A parcel can be paid once its cash is {{ $network ? 'here at head office' : 'handed in' }}.</p>
            <x-ui.table :headers="['Shipper', 'Ready to pay', $network ? 'Not at head office yet' : 'Not handed in yet', '']" data-cod-shippers>
                @foreach ($shippers as $row)
                    @php($shipper = $customers[$row->customer_id])
                    <tr wire:key="cod-shipper-{{ $row->customer_id }}">
                        <td class="px-4 py-3 text-sm"><a href="{{ route('customers.show', $shipper) }}" wire:navigate class="font-semibold text-link">{{ $shipper->business_name ?: $shipper->name }}</a><span class="block text-xs text-ink-faint">{{ in_array($shipper->id, $monthly, true) ? 'Billed monthly: gets all of their COD' : 'Your charges come off it' }}</span></td>
                        <td class="px-4 py-3 text-sm font-semibold tabular-nums text-ink">Rs {{ number_format((float) $row->ready, 2) }}<span class="block text-xs font-normal text-ink-faint">{{ $row->parcels }} {{ (int) $row->parcels === 1 ? 'parcel' : 'parcels' }}, oldest {{ $day($row->since) }}</span></td>
                        <td class="px-4 py-3 text-sm tabular-nums text-ink-muted">Rs {{ number_format((float) $row->total - (float) $row->ready, 2) }}</td>
                        <td class="px-4 py-3 text-right text-sm">@if ((float) $row->ready > 0)<a href="{{ route('cod.pay', $shipper) }}" wire:navigate class="font-semibold text-link">Pay Shipper</a>@endif</td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="mt-4">{{ $shippers->links() }}</div>
        @endif
    @elseif ($tab === 'deposits')
        @if ($deposits->isEmpty())
            <x-ui.empty-state title="Nothing handed in yet" description="Press Take Cash next to a rider when they bring in what they collected." />
        @else
            <x-ui.table :headers="['Deposit', 'From', 'Cash', 'Into', '']" data-cod-deposits>
                @foreach ($deposits as $row)
                    <tr wire:key="deposit-{{ $row->id }}" @class(['opacity-60' => $row->isCancelled()])>
                        <td class="px-4 py-3 text-sm"><span class="font-semibold text-ink">{{ $row->number() }}</span><span class="block text-xs text-ink-faint">{{ $row->deposit_date->format('d M Y') }}</span></td>
                        <td class="px-4 py-3 text-sm text-ink">{{ $row->from() }}@if ($row->note)<span class="block text-xs text-ink-faint">{{ $row->note }}</span>@endif</td>
                        <td class="px-4 py-3 text-sm tabular-nums text-ink">Rs {{ number_format((float) $row->counted, 2) }}@if ((float) $row->shortage > 0)<span class="block text-xs font-semibold text-danger">Short Rs {{ number_format((float) $row->shortage, 2) }} of Rs {{ number_format((float) $row->expected, 2) }}</span>@elseif ((float) $row->partner_charges > 0)<span class="block text-xs text-ink-faint">They kept Rs {{ number_format((float) $row->partner_charges, 2) }} of Rs {{ number_format((float) $row->expected, 2) }}</span>@endif</td>
                        <td class="px-4 py-3 text-sm text-ink-muted">{{ $row->shopAccount?->name ?? 'Cash in hand' }}</td>
                        <td class="px-4 py-3 text-right text-sm">@if ($row->isCancelled())<x-ui.badge variant="danger">Cancelled</x-ui.badge>@elseif (! $row->isAtOffice())<x-ui.button size="sm" variant="ghost" wire:click="cancelDeposit({{ $row->id }})" confirm="Cancel {{ $row->number() }}? {{ $row->courier ? 'They owe you this cash again, and their charges leave your expenses.' : 'The rider holds this cash again, and any shortage on it goes.' }}" confirm-label="Cancel Deposit">Cancel</x-ui.button>@endif</td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="mt-4">{{ $deposits->links() }}</div>
        @endif
    @else
        @if ($payouts->isEmpty())
            <x-ui.empty-state title="No payouts yet" description="Pay a shipper under Owed to shippers. Each payout keeps its own statement." />
        @else
            <x-ui.table :headers="['Payout', 'Shipper', 'COD', 'Paid', '']" data-cod-payouts>
                @foreach ($payouts as $row)
                    <tr wire:key="payout-{{ $row->id }}" @class(['opacity-60' => $row->isCancelled()])>
                        <td class="px-4 py-3 text-sm"><a href="{{ route('cod.payout', $row) }}" wire:navigate class="font-semibold text-link">{{ $row->number() }}</a><span class="block text-xs text-ink-faint">{{ $row->payout_date->format('d M Y') }}</span></td>
                        <td class="px-4 py-3 text-sm text-ink">{{ $row->customer?->business_name ?: $row->customer?->name }}</td>
                        <td class="px-4 py-3 text-sm tabular-nums text-ink-muted">Rs {{ number_format((float) $row->cod_total, 2) }}@if ((float) $row->tax_withheld > 0)<span class="block text-xs text-ink-faint">Tax Rs {{ number_format((float) $row->tax_withheld, 2) }}</span>@endif</td>
                        <td class="px-4 py-3 text-sm font-semibold tabular-nums text-ink">Rs {{ number_format((float) $row->net_amount, 2) }}<span class="block text-xs font-normal text-ink-faint">{{ (float) $row->net_amount > 0 ? ($row->shopAccount?->name ?? 'Cash') : '' }}</span></td>
                        <td class="px-4 py-3 text-right text-sm">@if ($row->isCancelled())<x-ui.badge variant="danger">Cancelled</x-ui.badge>@endif</td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="mt-4">{{ $payouts->links() }}</div>
        @endif

        @if ($taxHeld > 0 || $taxPayments->isNotEmpty())
            <x-ui.card title="Tax withheld from shippers" class="mt-4" data-cod-tax>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-ink-muted">Held and not paid over yet: <b class="tabular-nums text-ink" data-tax-held>Rs {{ number_format($taxHeld, 2) }}</b></p>
                    @if ($taxHeld > 0)<x-ui.button size="sm" variant="secondary" wire:click="openTax">Paid to Tax Department</x-ui.button>@endif
                </div>
                @if ($taxPayments->isNotEmpty())
                    <ul class="mt-3 divide-y divide-line text-sm">
                        @foreach ($taxPayments as $row)
                            <li wire:key="tax-{{ $row->id }}" class="flex items-center justify-between gap-3 py-2"><span class="text-ink">{{ $row->paid_on->format('d M Y') }}{{ $row->note ? ' · '.$row->note : '' }}</span><span class="shrink-0 tabular-nums text-ink">Rs {{ number_format((float) $row->amount, 2) }} <x-ui.button size="sm" variant="ghost" wire:click="cancelTax({{ $row->id }})" confirm="Cancel this tax payment?" confirm-label="Cancel Payment">Cancel</x-ui.button></span></li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        @endif
    @endif

    @if ($tab === 'riders')
        <x-ui.modal name="cod-take" max-width="lg">
            <form wire:submit="take" class="space-y-4 p-6" data-cod-take>
                @php($ticked = $toHandIn->whereIn('id', array_map('intval', $parcels)))
                <h2 class="text-lg font-bold text-ink">Cash from {{ $rider?->name() }}</h2>
                <fieldset class="max-h-60 space-y-2 overflow-y-auto"><legend class="text-sm font-semibold text-ink">Untick a parcel if its cash isn't here yet.</legend>
                    @foreach ($toHandIn as $parcel)
                        <label wire:key="take-{{ $parcel->id }}" class="flex items-center justify-between gap-2 text-sm text-ink"><span class="flex items-center gap-2"><input type="checkbox" wire:model.live="parcels" value="{{ $parcel->id }}" class="rounded border-line-strong text-link focus:ring-link">{{ $parcel->tracking_number }}, {{ $parcel->receiver_name }}</span><span class="shrink-0 tabular-nums">Rs {{ number_format((float) $parcel->cod_amount, 2) }}</span></label>
                    @endforeach
                </fieldset>
                <x-ui.error :messages="$errors->get('parcels')" />
                <p class="rounded-lg bg-surface-sunken px-3 py-2 text-sm text-ink">Should be <b class="tabular-nums" data-expected>Rs {{ number_format((float) $ticked->sum('cod_amount'), 2) }}</b> for {{ $ticked->count() }} {{ $ticked->count() === 1 ? 'parcel' : 'parcels' }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Cash counted" name="counted" for="codCounted" help="Any shortage is recorded against the rider"><x-ui.input wire:model="counted" id="codCounted" type="number" min="0" step="0.01" /></x-ui.field>
                    <x-ui.field label="Goes into" name="paidFrom" for="codInto" :help="$franchise ? $franchise->branch->name.' is a franchise: its COD goes into your account' : null"><select wire:model="paidFrom" id="codInto" class="{{ $selectClass }}">@if ($franchise)<option value="">Choose…</option>@else<option value="cash">Cash in hand</option>@endif @foreach ($franchise ? CourierNetwork::officeAccounts($franchise->shop_id) : $accounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Date" name="date" for="codDate"><x-ui.input wire:model="date" id="codDate" type="date" /></x-ui.field>
                    <x-ui.field label="Note" name="note" for="codNote" help="Optional"><x-ui.input wire:model="note" id="codNote" /></x-ui.field>
                </div>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cod-take' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>

        <x-ui.modal name="cod-partner" max-width="lg">
            <form wire:submit="takePartner" class="space-y-4 p-6" data-cod-partner>
                @php($ticked = $fromPartner->whereIn('id', array_map('intval', $parcels)))
                @php($kept = is_numeric($counted) ? round((float) $ticked->sum('cod_amount') - (float) $counted, 2) : null)
                <h2 class="text-lg font-bold text-ink">COD from {{ CourierKey::tryFrom($partner)?->label() }}</h2>
                <fieldset class="max-h-60 space-y-2 overflow-y-auto"><legend class="text-sm font-semibold text-ink">Tick the parcels on their statement.</legend>
                    @foreach ($fromPartner as $parcel)
                        <label wire:key="partner-{{ $parcel->id }}" class="flex items-center justify-between gap-2 text-sm text-ink"><span class="flex items-center gap-2"><input type="checkbox" wire:model.live="parcels" value="{{ $parcel->id }}" class="rounded border-line-strong text-link focus:ring-link">{{ $parcel->tracking_number }}{{ $parcel->forward ? ' ('.$parcel->forward->tracking_number.')' : '' }}</span><span class="shrink-0 tabular-nums">Rs {{ number_format((float) $parcel->cod_amount, 2) }}</span></label>
                    @endforeach
                </fieldset>
                <x-ui.error :messages="$errors->get('parcels')" />
                <p class="rounded-lg bg-surface-sunken px-3 py-2 text-sm text-ink">COD on them <b class="tabular-nums">Rs {{ number_format((float) $ticked->sum('cod_amount'), 2) }}</b>@if ($kept !== null && $kept > 0) · they kept <b class="tabular-nums" data-kept>Rs {{ number_format($kept, 2) }}</b>, saved as an expense @endif</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="They paid you" name="counted" for="partnerPaid" help="After their charges and anything they withheld"><x-ui.input wire:model.live.debounce.400ms="counted" id="partnerPaid" type="number" min="0" step="0.01" /></x-ui.field>
                    <x-ui.field label="Goes into" name="paidFrom" for="partnerInto" :help="$partnerBranch ? 'Cash is '.$partnerBranch.'\'s until it is sent to head office. An account must be head office\'s.' : null"><select wire:model="paidFrom" id="partnerInto" class="{{ $selectClass }}"><option value="cash">Cash in hand</option>@foreach ($accounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Date" name="date" for="partnerDate"><x-ui.input wire:model="date" id="partnerDate" type="date" /></x-ui.field>
                    <x-ui.field label="Note" name="note" for="partnerNote" help="Optional, like their statement number"><x-ui.input wire:model="note" id="partnerNote" /></x-ui.field>
                </div>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cod-partner' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>

        <x-ui.modal name="cod-advance" max-width="md">
            <form wire:submit="saveAdvance" class="space-y-4 p-6" data-cod-advance>
                <h2 class="text-lg font-bold text-ink">{{ $advanceAction === 'written_off' ? 'Stop expecting it back?' : 'Repaid by '.$rider?->name() }}</h2>
                @if ($advanceAction === 'written_off')<p class="text-sm text-ink-muted">{{ $rider?->name() }} no longer owes it, and it counts as an expense. The shipper is still paid in full.</p>@endif
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Amount" name="amount" for="advanceAmount"><x-ui.input wire:model="amount" id="advanceAmount" type="number" min="0" step="0.01" /></x-ui.field>
                    <x-ui.field label="Date" name="date" for="advanceDate"><x-ui.input wire:model="date" id="advanceDate" type="date" /></x-ui.field>
                    @if ($advanceAction !== 'written_off')<x-ui.field label="Goes into" name="paidFrom" for="advanceInto"><select wire:model="paidFrom" id="advanceInto" class="{{ $selectClass }}"><option value="cash">Cash in hand</option>@foreach ($accounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></x-ui.field>@endif
                    <x-ui.field label="Note" name="note" for="advanceNote" help="Optional"><x-ui.input wire:model="note" id="advanceNote" /></x-ui.field>
                </div>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cod-advance' })">Back</x-ui.button><x-ui.button type="submit">{{ $advanceAction === 'written_off' ? 'Write Off' : 'Save' }}</x-ui.button></div>
            </form>
        </x-ui.modal>
    @elseif ($tab === 'payouts')
        <x-ui.modal name="cod-tax" max-width="md">
            <form wire:submit="payTax" class="space-y-4 p-6">
                <h2 class="text-lg font-bold text-ink">Tax paid over</h2>
                <p class="text-sm text-ink-muted">Record it after you have paid it. Nothing is sent to FBR from here.</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Amount" name="amount" for="taxAmount"><x-ui.input wire:model="amount" id="taxAmount" type="number" min="0" step="0.01" /></x-ui.field>
                    <x-ui.field label="Date" name="date" for="taxDate"><x-ui.input wire:model="date" id="taxDate" type="date" /></x-ui.field>
                    <x-ui.field label="Paid from" name="paidFrom" for="taxFrom"><select wire:model="paidFrom" id="taxFrom" class="{{ $selectClass }}"><option value="cash">Cash in hand</option>@foreach ($accounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Note" name="note" for="taxNote" help="Optional, like the CPR number"><x-ui.input wire:model="note" id="taxNote" /></x-ui.field>
                </div>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cod-tax' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
