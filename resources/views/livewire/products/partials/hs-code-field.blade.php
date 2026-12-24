{{-- The product form's PCT / HS code (products.index), for sales tax invoices: shown when the shop adds sales tax.
     A shop reporting to FBR also sets the product's FBR sale type and unit. --}}
@if (Auth::user()->shop?->sales_tax_enabled)
    <x-ui.field label="HS code" name="hs_code" for="hs_code" help="The PCT / HS heading on your sales tax invoices, like 8517.1300" class="sm:max-w-xs">
        <x-ui.input wire:model="hs_code" id="hs_code" autocomplete="off" class="font-mono" data-hs-code />
    </x-ui.field>
    @if (\App\Fiscal\TaxRules::reportsTo(Auth::user()->shop) === \App\Enums\TaxAuthority::Fbr)
        <div class="grid gap-3 sm:grid-cols-2" data-fbr-product-fields>
            <x-ui.field label="FBR sale type" name="fbr_sale_type" for="fbr_sale_type" help="How FBR's digital invoice describes this item.">
                <x-ui.select wire:model="fbr_sale_type" id="fbr_sale_type">
                    <option value="">{{ \App\Enums\FbrSaleType::Standard->label() }}</option>
                    @foreach (\App\Enums\FbrSaleType::cases() as $type)
                        @if ($type !== \App\Enums\FbrSaleType::Standard)
                            <option value="{{ $type->value }}">{{ $type->label() }}</option>
                        @endif
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="FBR unit" name="fbr_uom" for="fbr_uom" help="As FBR's list names it. Blank: {{ config('tax_authorities.fbr.default_uom') }}.">
                <x-ui.input wire:model="fbr_uom" id="fbr_uom" autocomplete="off" maxlength="60" />
            </x-ui.field>
        </div>
    @endif
@endif
