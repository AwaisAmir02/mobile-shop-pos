<?php

use App\Actions\Quotations;
use App\Enums\CompanyTool;
use App\Enums\Currency;
use App\Enums\QuotationKind;
use App\Enums\QuotationStatus;
use App\Enums\WholesaleTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\ShopAccount;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Quotations and proforma invoices (Company group P1, App\Actions\Quotations):
 * quote a customer products from stock and lines by description, print it,
 * and when they agree, turn it into a sale, a sales order (a business that
 * books orders) or a project (an agency).
 */
new #[Layout('layouts.app')] #[Title('Quotations')] class extends Component
{
    use Toasts;

    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

    public ?int $editingId = null;
    public string $customerId = '';
    public string $kind = 'quotation';
    public string $quoteDate = '';
    public string $validUntil = '';
    public string $discount = '';
    public string $note = '';
    public string $terms = '';
    /** Blank for rupees, else a Currency code. */
    public string $currency = '';
    /** @var list<array{product_id: string, description: string, quantity: string, unit_price: string, discount: string}> */
    public array $lines = [];

    public ?int $convertingId = null;
    public string $convertTo = 'sale';
    public string $amountPaid = '';
    public string $paidInto = 'cash';
    public string $projectName = '';
    /** Rupees for one unit of a foreign quotation's currency, given when it is accepted. */
    public string $exchangeRate = '';

    /** The enquiry this new quotation is made from ("Make quotation" on Enquiries); saving it wins the enquiry. */
    public ?int $enquiryId = null;

    public function mount(): void
    {
        $enquiry = \App\Actions\Enquiries::openFor(Auth::user()->shop, request()->query('enquiry'));

        if ($enquiry?->customer_id) {
            $this->openForm();
            $this->enquiryId = $enquiry->id;
            $this->customerId = (string) $enquiry->customer_id;
            $this->note = mb_substr(trim($enquiry->reference().($enquiry->interest ? ': '.$enquiry->interest : '')), 0, 1000);
        }
    }

    public function openForm(?int $id = null): void
    {
        $this->resetErrorBag();
        $this->editingId = $id;
        $this->enquiryId = null;

        if ($id === null) {
            $this->reset('customerId', 'validUntil', 'discount', 'note', 'terms', 'currency');
            $this->kind = QuotationKind::Quotation->value;
            $this->quoteDate = BatchExpiry::today();
            $this->lines = [$this->blankLine()];
        } else {
            $quotation = Quotation::with('lines')->findOrFail($id);
            $this->customerId = (string) $quotation->customer_id;
            $this->kind = $quotation->kind->value;
            $this->quoteDate = $quotation->quote_date->toDateString();
            $this->validUntil = (string) $quotation->valid_until?->toDateString();
            $this->discount = (float) $quotation->discount > 0 ? (string) (0 + $quotation->discount) : '';
            $this->note = (string) $quotation->note;
            $this->terms = (string) $quotation->terms;
            $this->currency = (string) $quotation->currency?->value;
            $this->lines = $quotation->lines->map(fn ($line) => [
                'product_id' => (string) $line->product_id,
                'description' => $line->isProduct() ? '' : $line->description,
                'quantity' => \App\Support\Quantity::plain($line->quantity),
                'unit_price' => (string) (0 + $line->unit_price),
                'discount' => (float) $line->discount > 0 ? (string) (0 + $line->discount) : '',
            ])->all();
        }

        $this->dispatch('open-modal', name: 'quotation-form');
    }

    public function addLine(): void
    {
        $this->lines[] = $this->blankLine();
    }

    public function removeLine(int $i): void
    {
        unset($this->lines[$i]);
        $this->lines = array_values($this->lines);
    }

    /** Picking a product fills its selling price, once, on a quotation in rupees. */
    public function updatedLines(mixed $value, string $key): void
    {
        if ($this->currency === '' && preg_match('/^(\d+)\.product_id$/', $key, $m) === 1 && filled($value) && ($this->lines[$m[1]]['unit_price'] ?? '') === '') {
            $this->lines[$m[1]]['unit_price'] = (string) (0 + (Product::find((int) $value)?->price ?? 0));
        }
    }

    public function save(): void
    {
        try {
            $make = fn () => Quotations::save(
                $this->editingId ? Quotation::findOrFail($this->editingId) : null,
                Auth::user()->shop_id,
                (int) $this->customerId,
                QuotationKind::from($this->kind),
                $this->quoteDate,
                $this->validUntil ?: null,
                $this->lines,
                (float) ($this->discount ?: 0),
                $this->note,
                $this->terms,
                Auth::id(),
                $this->currency,
            );
            $enquiry = $this->editingId === null && $this->enquiryId ? \App\Actions\Enquiries::openFor(Auth::user()->shop, $this->enquiryId) : null;
            $quotation = $enquiry ? \App\Actions\Enquiries::convert($enquiry, \App\Enums\EnquiryOutcome::Quotation, $make) : $make();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'quotation-form');
        $this->toastSuccess($quotation->reference().' saved.'.($enquiry ? ' '.$enquiry->reference().' is won.' : ''));
        $this->enquiryId = null;
    }

    public function startConvert(int $id): void
    {
        $quotation = Quotation::findOrFail($id);
        $this->convertingId = $id;
        $this->convertTo = 'sale';
        $this->amountPaid = '';
        $this->paidInto = 'cash';
        $this->projectName = '';
        $this->exchangeRate = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'quotation-convert');
    }

    public function convert(): void
    {
        $quotation = Quotation::findOrFail((int) $this->convertingId);
        $this->resetErrorBag();

        try {
            $account = is_numeric($this->paidInto) ? (int) $this->paidInto : null;
            $message = match ($this->convertTo) {
                'sales_order' => 'Booked as order #'.Quotations::toSalesOrder($quotation, Auth::id())->id.'.',
                'project' => 'Started as project '.Quotations::toProject($quotation, $this->projectName, Auth::id(), $this->exchangeRate)->reference().'.',
                default => 'Billed as '.Quotations::toSale($quotation, (float) ($this->amountPaid ?: 0), $account !== null ? 'account' : 'cash', $account, Auth::id(),
                    $this->exchangeRate)->invoiceNumber().'.',
            };
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'quotation-convert');
        $this->toastSuccess($message);
    }

    public function decline(int $id): void
    {
        $this->decide(fn () => Quotations::decline(Quotation::findOrFail($id)), 'Marked as declined.');
    }

    public function cancelQuotation(int $id): void
    {
        $this->decide(fn () => Quotations::cancel(Quotation::findOrFail($id), 'Cancelled from Quotations'), 'Cancelled.');
    }

    protected function decide(\Closure $action, string $done): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess($done);
    }

    protected function blankLine(): array
    {
        return ['product_id' => '', 'description' => '', 'quantity' => '1', 'unit_price' => '', 'discount' => ''];
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;

        return [
            'quotations' => Quotation::query()->with(['customer', 'sale', 'project'])
                ->when(
                    $this->show === 'open',
                    fn ($q) => $q->where('status', QuotationStatus::Open->value)->orderByDesc('quote_date'),
                    fn ($q) => $q->where('status', '!=', QuotationStatus::Open->value)->latest('decided_at')->limit(100))
                ->orderByDesc('number')
                ->get(),
            'customers' => Customer::query()->orderBy('name')->limit(500)->get(['id', 'name', 'business_name', 'phone']),
            'products' => Product::query()->orderBy('name')->get(['id', 'name', 'unit', 'price']),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
            'converting' => $this->convertingId ? Quotation::with('lines')->find($this->convertingId) : null,
            'booksOrders' => $shop->usesTool(WholesaleTool::SalesOrders),
            'runsProjects' => $shop->usesTool(CompanyTool::Projects),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Price it for the customer, print it, and bill it when they agree">Quotations</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="['open' => 'Open', 'done' => 'Accepted, declined & cancelled']" label="Show" class="max-w-md" />
        <x-ui.button wire:click="openForm" data-new-quotation>New Quotation</x-ui.button>
    </div>

    @if ($quotations->isEmpty())
        <x-ui.empty-state title="No quotations here" description="Make one with the products or work you are offering, then print it or turn it into a bill." />
    @else
        <x-ui.table :headers="['Quotation', 'Customer', 'Date', 'Valid until', 'Amount', '']" data-quotations>
            @foreach ($quotations as $quotation)
                <tr wire:key="quotation-{{ $quotation->id }}">
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $quotation->reference() }}
                        <span class="block text-xs font-normal text-ink-faint">{{ $quotation->kind->label() }} · {{ $quotation->statusLabel() }}</span>
                    </td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $quotation->customer?->business_name ?: $quotation->customer?->name }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $quotation->quote_date->format('d M Y') }}</td>
                    <td class="px-4 py-2.5 text-sm {{ $quotation->isExpired() ? 'text-danger' : 'text-ink-muted' }}">{{ $quotation->valid_until?->format('d M Y') ?? '—' }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $quotation->money($quotation->netTotal()) }}</td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        <a href="{{ route('quotations.pdf', $quotation) }}" class="text-xs font-semibold text-link">PDF</a>
                        @if ($quotation->isOpen())
                            <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $quotation->id }})">Edit</x-ui.button>
                            <x-ui.button size="sm" wire:click="startConvert({{ $quotation->id }})" data-accept="{{ $quotation->id }}">Accept</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="decline({{ $quotation->id }})" confirm="Mark {{ $quotation->reference() }} as declined?">Declined</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="cancelQuotation({{ $quotation->id }})" confirm="Cancel {{ $quotation->reference() }}?">Cancel</x-ui.button>
                        @elseif ($quotation->sale)
                            <a href="{{ route('sales.show', $quotation->sale) }}" class="ml-2 text-xs font-semibold text-link">{{ $quotation->sale->invoiceNumber() }}</a>
                        @elseif ($quotation->project)
                            <a href="{{ route('projects.show', $quotation->project) }}" class="ml-2 text-xs font-semibold text-link">{{ $quotation->project->reference() }}</a>
                        @elseif ($quotation->sales_order_id)
                            <a href="{{ route('sales-orders.show', $quotation->sales_order_id) }}" class="ml-2 text-xs font-semibold text-link">Order #{{ $quotation->sales_order_id }}</a>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="quotation-form" max-width="2xl">
        <form wire:submit="save" class="space-y-4 p-6" data-quotation-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit quotation' : 'New quotation' }}</h2>
            @if ($enquiryId)
                <p class="text-sm text-ink-muted" data-from-enquiry="{{ $enquiryId }}">From an enquiry: saving this quotation marks the enquiry as won.</p>
            @endif
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Customer" name="customerId" for="quoteCustomer">
                    <select wire:model="customerId" id="quoteCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($customers as $customer)
                            <option value="{{ $customer->id }}">{{ $customer->business_name ?: $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Document" name="kind" for="quoteKind">
                    <select wire:model="kind" id="quoteKind" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        @foreach (\App\Enums\QuotationKind::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->label() }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Date" name="quoteDate" for="quoteDate"><x-ui.input wire:model="quoteDate" id="quoteDate" type="date" /></x-ui.field>
                <x-ui.field label="Valid until" name="validUntil" for="quoteValidUntil" help="Optional"><x-ui.input wire:model="validUntil" id="quoteValidUntil" type="date" /></x-ui.field>
                <x-ui.field label="Priced in" name="currency" for="quoteCurrency" help="A foreign customer: no sales tax on it">
                    <select wire:model.live="currency" id="quoteCurrency" data-quote-currency
                        class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Pakistani rupee (PKR)</option>
                        @foreach (Currency::options() as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            </div>

            <div class="space-y-2">
                <x-ui.error :messages="$errors->get('lines')" />
                @foreach ($lines as $i => $line)
                    <div class="grid grid-cols-12 gap-2" wire:key="qline-{{ $i }}" data-quotation-line>
                        <select wire:model.live="lines.{{ $i }}.product_id" aria-label="Product"
                            class="col-span-12 sm:col-span-3 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                            <option value="">No product: describe it →</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}">{{ $product->name }}</option>
                            @endforeach
                        </select>
                        <x-ui.input wire:model="lines.{{ $i }}.description" class="col-span-12 sm:col-span-3"
                            :placeholder="$line['product_id'] !== '' ? 'Optional wording' : 'What you are quoting'" aria-label="Description" />
                        <x-ui.input wire:model="lines.{{ $i }}.quantity" class="col-span-3 sm:col-span-1" type="number" min="0" step="0.001"
                            placeholder="Qty" aria-label="Quantity" />
                        <x-ui.input wire:model="lines.{{ $i }}.unit_price" class="col-span-4 sm:col-span-2" type="number" min="0" step="0.01"
                            :placeholder="'Rate'.($currency !== '' ? ' ('.$currency.')' : '')" aria-label="Rate" />
                        <x-ui.input wire:model="lines.{{ $i }}.discount" class="col-span-3 sm:col-span-2" type="number" min="0" step="0.01"
                            placeholder="Disc." aria-label="Discount" />
                        <x-ui.button size="sm" variant="ghost" class="col-span-2 sm:col-span-1" wire:click="removeLine({{ $i }})" aria-label="Remove line">✕</x-ui.button>
                        <x-ui.error class="col-span-12" :messages="array_merge(
                            $errors->get('lines.'.$i.'.product_id'), $errors->get('lines.'.$i.'.quantity'),
                            $errors->get('lines.'.$i.'.unit_price'), $errors->get('lines.'.$i.'.discount'))" />
                    </div>
                @endforeach
                <x-ui.button size="sm" variant="ghost" wire:click="addLine">Add a line</x-ui.button>
            </div>

            <div class="grid gap-3 sm:grid-cols-3">
                <x-ui.field :label="'Discount on the whole ('.($currency !== '' ? $currency : 'Rs').')'" name="discount" for="quoteDiscount" help="Optional">
                    <x-ui.input wire:model="discount" id="quoteDiscount" type="number" min="0" step="0.01" />
                </x-ui.field>
            </div>
            <x-ui.field label="Note" name="note" for="quoteNote" help="Optional, printed on it">
                <textarea wire:model="note" id="quoteNote" rows="2"
                    class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
            </x-ui.field>
            <x-ui.field label="Terms" name="terms" for="quoteTerms" help="Optional: payment, delivery, warranty">
                <textarea wire:model="terms" id="quoteTerms" rows="2"
                    class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
            </x-ui.field>
            @if ($currency !== '')
                <p class="text-xs text-ink-faint" data-foreign-quote-note>Prices are in {{ $currency }}, with no sales tax. When it is accepted you give the exchange rate:
                    a sale is booked in rupees at that rate and paid in {{ $currency }} from the bill, and a project is billed in {{ $currency }}.</p>
            @else
                <p class="text-xs text-ink-faint">Sales tax isn't part of the quoted prices: the printed quotation shows it at your current rates, and the bill charges it at the rates on the day.</p>
            @endif
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'quotation-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    @include('livewire.quotations.partials.convert-modal')
</div>
