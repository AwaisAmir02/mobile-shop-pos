<?php

use App\Actions\Quotations;
use App\Enums\CompanyTool;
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
    /** @var list<array{product_id: string, description: string, quantity: string, unit_price: string, discount: string}> */
    public array $lines = [];

    public ?int $convertingId = null;
    public string $convertTo = 'sale';
    public string $amountPaid = '';
    public string $paidInto = 'cash';
    public string $projectName = '';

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
            $this->reset('customerId', 'validUntil', 'discount', 'note', 'terms');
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

    /** Picking a product fills its selling price, once. */
    public function updatedLines(mixed $value, string $key): void
    {
        if (preg_match('/^(\d+)\.product_id$/', $key, $m) === 1 && filled($value) && ($this->lines[$m[1]]['unit_price'] ?? '') === '') {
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
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'quotation-convert');
    }

    public function convert(): void
    {
        $quotation = Quotation::findOrFail((int) $this->convertingId);

        try {
            $message = match ($this->convertTo) {
                'sales_order' => 'Booked as order #'.Quotations::toSalesOrder($quotation, Auth::id())->id.'.',
                'project' => 'Started as project '.Quotations::toProject($quotation, $this->projectName, Auth::id())->reference().'.',
                default => 'Billed as '.Quotations::toSale($quotation, (float) ($this->amountPaid ?: 0), is_numeric($this->paidInto) ? 'account' : 'cash', is_numeric($this->paidInto) ? (int) $this->paidInto : null, Auth::id())->invoiceNumber().'.',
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
                ->when($this->show === 'open', fn ($q) => $q->where('status', QuotationStatus::Open->value)->orderByDesc('quote_date'), fn ($q) => $q->where('status', '!=', QuotationStatus::Open->value)->latest('decided_at')->limit(100))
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
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $quotation->reference() }}<span class="block text-xs font-normal text-ink-faint">{{ $quotation->kind->label() }} · {{ $quotation->statusLabel() }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $quotation->customer?->business_name ?: $quotation->customer?->name }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $quotation->quote_date->format('d M Y') }}</td>
                    <td class="px-4 py-2.5 text-sm {{ $quotation->isExpired() ? 'text-danger' : 'text-ink-muted' }}">{{ $quotation->valid_until?->format('d M Y') ?? '—' }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format($quotation->netTotal(), 2) }}</td>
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
            </div>

            <div class="space-y-2">
                <x-ui.error :messages="$errors->get('lines')" />
                @foreach ($lines as $i => $line)
                    <div class="grid grid-cols-12 gap-2" wire:key="qline-{{ $i }}" data-quotation-line>
                        <select wire:model.live="lines.{{ $i }}.product_id" class="col-span-4 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" aria-label="Product">
                            <option value="">No product: describe it →</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}">{{ $product->name }}</option>
                            @endforeach
                        </select>
                        <x-ui.input wire:model="lines.{{ $i }}.description" class="col-span-3" :placeholder="$line['product_id'] !== '' ? 'Optional wording' : 'What you are quoting'" aria-label="Description" />
                        <x-ui.input wire:model="lines.{{ $i }}.quantity" class="col-span-1" type="number" min="0" step="0.001" aria-label="Quantity" />
                        <x-ui.input wire:model="lines.{{ $i }}.unit_price" class="col-span-2" type="number" min="0" step="0.01" placeholder="Rate" aria-label="Rate" />
                        <x-ui.input wire:model="lines.{{ $i }}.discount" class="col-span-1" type="number" min="0" step="0.01" placeholder="Disc." aria-label="Discount" />
                        <x-ui.button size="sm" variant="ghost" class="col-span-1" wire:click="removeLine({{ $i }})" aria-label="Remove line">✕</x-ui.button>
                        <x-ui.error class="col-span-12" :messages="array_merge($errors->get('lines.'.$i.'.product_id'), $errors->get('lines.'.$i.'.quantity'), $errors->get('lines.'.$i.'.unit_price'), $errors->get('lines.'.$i.'.discount'))" />
                    </div>
                @endforeach
                <x-ui.button size="sm" variant="ghost" wire:click="addLine">Add a line</x-ui.button>
            </div>

            <div class="grid gap-3 sm:grid-cols-3">
                <x-ui.field label="Discount on the whole (Rs)" name="discount" for="quoteDiscount" help="Optional"><x-ui.input wire:model="discount" id="quoteDiscount" type="number" min="0" step="0.01" /></x-ui.field>
            </div>
            <x-ui.field label="Note" name="note" for="quoteNote" help="Optional, printed on it"><textarea wire:model="note" id="quoteNote" rows="2" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            <x-ui.field label="Terms" name="terms" for="quoteTerms" help="Optional: payment, delivery, warranty"><textarea wire:model="terms" id="quoteTerms" rows="2" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            <p class="text-xs text-ink-faint">Sales tax isn't part of the quoted prices: the printed quotation shows it at your current rates, and the bill charges it at the rates on the day.</p>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'quotation-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="quotation-convert" max-width="md">
        <form wire:submit="convert" class="space-y-4 p-6" data-quotation-convert>
            <h2 class="text-lg font-bold text-ink">Accept {{ $converting?->reference() }}</h2>
            <x-ui.field label="Turn it into" name="convertTo" for="convertTo">
                <select wire:model.live="convertTo" id="convertTo" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="sale">A sale: bill it now</option>
                    @if ($booksOrders)
                        <option value="sales_order">A sales order: deliver later</option>
                    @endif
                    @if ($runsProjects)
                        <option value="project">A project: bill it milestone by milestone</option>
                    @endif
                </select>
            </x-ui.field>
            @if ($convertTo === 'sale')
                <p class="text-sm text-ink-muted">Products leave stock at the quoted prices, and your sales tax is added on the bill.</p>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Paid now (Rs)" name="amountPaid" for="convertPaid" help="Leave empty to bill it on their account"><x-ui.input wire:model="amountPaid" id="convertPaid" type="number" min="0" step="0.01" /></x-ui.field>
                    <x-ui.field label="Paid by" name="paidInto" for="convertPaidInto">
                        <select wire:model="paidInto" id="convertPaidInto" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                            <option value="cash">Cash</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </x-ui.field>
                </div>
            @elseif ($convertTo === 'project')
                <p class="text-sm text-ink-muted">Each line becomes a milestone, billed when you reach it.</p>
                <x-ui.field label="Project name" name="projectName" for="convertProjectName" help="Optional"><x-ui.input wire:model="projectName" id="convertProjectName" /></x-ui.field>
            @else
                <p class="text-sm text-ink-muted">The products are held for the customer until the order is delivered.</p>
            @endif
            <x-ui.error :messages="array_merge($errors->get('convert'), $errors->get('amountPaid'))" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'quotation-convert' })">Cancel</x-ui.button><x-ui.button type="submit">Accept</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
