<?php

namespace App\Actions;

use App\Enums\SalePaymentMethod;
use App\Enums\StockMovementKind;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\BranchStock;
use App\Support\FoodCharges;
use App\Support\SalesTax;
use App\Enums\PriceTier;
use App\Support\Imei;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateSale
{
    public static function handle(
        array $lines,
        float $invoiceDiscount,
        ?int $customerId,
        ?int $userId,
        string $saleDate,
        float $amountPaid,
        ?int $shopId = null,
        array $attributes = [],
        ?string $paymentMethod = null,
        ?int $shopAccountId = null,
        array $installments = [],
        ?array $tradeIn = null,
        float $storeCredit = 0.0,
        bool $applyPromotions = false,
        ?array $prescription = null,
        float $deliveryCharge = 0.0,
        ?array $delivery = null,
        array $services = [],
        array $prepaid = [],
        // Food group: {order_type, tip, tip_employee_id, food_order_id}; null for every other sale.
        ?array $food = null,
        // The shop's own sales tax (App\Support\SalesTax) on a bill that isn't a food bill: the register,
        // a delivered sales order, a quotation, a milestone or a retainer ask for it. Off for the rest.
        bool $salesTax = false,
        // Retail: the customer's loyalty points used on this sale (App\Actions\LoyaltyPoints), the register only.
        int $loyaltyPoints = 0,
    ): Sale {
        return DB::transaction(function () use (
            $lines, $invoiceDiscount, $customerId, $userId, $saleDate, $amountPaid, $shopId, $attributes, $paymentMethod, $shopAccountId,
            $installments, $tradeIn, $storeCredit, $applyPromotions, $prescription, $deliveryCharge, $delivery, $services, $prepaid, $food,
            $salesTax, $loyaltyPoints,
        ) {
            $subtotal = 0;
            $allItemsData = [];
            $redemptions = [];
            // Only the register asks; WhatsApp and online orders sell at their own prices.
            $running = null;
            // [PendingStockMovement, first item index, after its last] per product line, logged once the items exist.
            $pendingStock = [];
            // Round B: the branch the sale is recorded at, worked out once: an explicit branch_id (online orders
            // at Main, a food order's, a job card's, a sales order's), else where whoever is selling works. With
            // per-branch stock on, it sells only that branch's batches ($pool); off, the shop's one pool (null).
            $saleShopId = $shopId ?? (int) auth()->user()?->shop_id;
            $pool = null;

            if ($saleShopId) {
                $attributes['branch_id'] = (int) ($attributes['branch_id'] ?? BranchContext::current()->recordingBranchIdFor($saleShopId));
                $pool = BranchStock::pool($saleShopId, $attributes['branch_id']);
            }

            foreach ($lines as $line) {
                $productQuery = Product::whereKey($line['product_id']);

                if ($shopId !== null) {
                    $productQuery->where('shop_id', $shopId);
                }

                $product = $productQuery->lockForUpdate()->firstOrFail();
                $product->unit->assertQuantity($line['quantity'], "lines.{$product->id}", $product->name);
                // A trade scheme's free pieces (W9) go out on the same line, priced at nothing.
                $free = ! empty($line['scheme_id']) ? Quantity::normalize($line['scheme_free'] ?? 0) : 0;
                $quantity = Quantity::add(Quantity::normalize($line['quantity']), $free);

                BranchStock::assertCovers($product, $quantity, $pool, "lines.{$product->id}");

                $allocations = ConsumeStockFifo::handle($product, $quantity, $pool);
                BatchExpiry::assertNotDrawingExpired($product, $allocations, "lines.{$product->id}");
                if ($applyPromotions) {
                    $running ??= Promotions::runningOn($shopId ?? $product->shop_id, Carbon::parse($saleDate)->toDateString());
                }

                // A wholesale customer's trade price (PriceTiers) is the line's price unless the
                // cashier typed one; it is also the list price, so it never reads as overridden.
                $tierPrice = isset($line['tier_price']) ? (float) $line['tier_price'] : null;
                $subLines = $free > 0
                    ? Promotions::priceLineWithFree($product, $line['custom_price'] ?? $tierPrice, (float) $line['discount'], $allocations, $free)
                    : Promotions::priceLine($product, $line['custom_price'] ?? $tierPrice, (float) $line['discount'], $allocations, $running);

                if ($free > 0) {
                    $lineCost = (float) array_sum(array_map(fn (array $a) => Quantity::money($a['cost_price'] ?? 0, $a['quantity']), $allocations));
                    $redemptions[] = [(int) $line['scheme_id'], $product->id, $free, (float) $quantity > 0 ? $lineCost * (float) $free / (float) $quantity : 0.0];
                }
                $tier = $tierPrice !== null ? ['list_price' => $tierPrice, 'price_tier' => $line['price_tier'] ?? PriceTier::Trade->value] : [];

                // The pack it was sold in (strip, box…), when the line was whole packs.
                $pack = SaleItem::packAttributes($line['pack_name'] ?? null, $line['pack_size'] ?? null, $quantity);
                $firstItem = count($allItemsData);

                foreach ($subLines as $subLine) {
                    $subtotal += $subLine['line_total'];
                    $allItemsData[] = array_merge($subLine, [
                        'product_id' => $product->id,
                        'product_name' => $product->name,
                        'product_type' => $product->type,
                        'unit' => $product->unit,
                    ], $pack, SaleItem::warrantyAttributesFor($product), $tier);
                }

                $pendingStock[] = [StockMovements::change($product, Quantity::subtract(0, $quantity)), $firstItem, count($allItemsData)];
            }

            // Services, memberships and package sessions (Services group): lines with no stock.
            if ($services !== []) {
                $priced = ServiceLines::price($services, $shopId ?? (int) auth()->user()?->shop_id, $customerId, $saleDate);
                $allItemsData = array_merge($allItemsData, $priced['items']);
                $subtotal += $priced['subtotal'];
            }

            $subtotal = round($subtotal, 2);
            $invoiceDiscount = min($invoiceDiscount, $subtotal);
            // O2: what the customer pays for delivery is part of the sale, after any discount.
            $deliveryCharge = round(max(0.0, $deliveryCharge), 2);

            // Food group: the service charge and the shop's own sales tax (one calculation, FoodCharges),
            // at the rate for how this bill is paid, and a tip held for the staff member. Never for other sales.
            $foodColumns = [];
            $foodAdded = 0.0;

            if ($food !== null) {
                $charges = FoodCharges::compute(Shop::findOrFail($shopId ?? (int) auth()->user()?->shop_id), $food['order_type'] ?? null, $subtotal - $invoiceDiscount, $paymentMethod, $shopAccountId);
                $tip = round(max(0.0, (float) ($food['tip'] ?? 0)), 2);
                $foodAdded = round($charges['added'] + $tip, 2);
                $foodColumns = [
                    'service_charge' => $charges['service_charge'],
                    'tax_amount' => $charges['tax_amount'],
                    'tax_rate' => $charges['tax_rate'],
                    'tax_inclusive' => $charges['tax_inclusive'],
                    'tip_amount' => $tip,
                    'tip_employee_id' => $tip > 0 ? ($food['tip_employee_id'] ?? null) : null,
                    'food_order_id' => $food['food_order_id'] ?? null,
                ];
            } elseif ($salesTax) {
                // On what the lines come to after the discount; a delivery charge stays outside it. A food or
                // school shop's tax is its food bills' and fee vouchers' alone (Food setup).
                $taxShop = Shop::findOrFail($shopId ?? (int) auth()->user()?->shop_id);
                $tax = $taxShop->isFood() || $taxShop->isEducation() ? SalesTax::none() : SalesTax::compute($taxShop, $subtotal - $invoiceDiscount, $paymentMethod, $shopAccountId);

                if ($tax['tax_amount'] > 0) {
                    $foodAdded = $tax['added'];
                    $foodColumns = ['tax_amount' => $tax['tax_amount'], 'tax_rate' => $tax['tax_rate'], 'tax_inclusive' => $tax['tax_inclusive']];
                }
            }

            $sale = new Sale(array_merge($attributes, [
                'user_id' => $userId,
                'customer_id' => $customerId,
                'subtotal' => $subtotal,
                'discount_amount' => $invoiceDiscount,
                'total' => $foodAdded > 0 ? round($subtotal - $invoiceDiscount + $deliveryCharge + $foodAdded, 2) : $subtotal - $invoiceDiscount + $deliveryCharge,
            ], $deliveryCharge > 0 ? ['delivery_charge' => $deliveryCharge] : [], $foodColumns));

            if ($shopId !== null) {
                $sale->shop_id = $shopId;
            }

            $sale->created_at = Carbon::parse($saleDate)->setTimeFrom(now());
            $sale->save();

            $createdItems = [];

            foreach ($allItemsData as $itemData) {
                $createdItems[] = $sale->items()->create(array_merge($itemData, ['shop_id' => $sale->shop_id]));
            }

            // A taxed bill is a sales tax invoice: its own number, and each line's share of the tax.
            TaxInvoices::issue($sale, $createdItems);
            // ...reported to the shop's tax authority once saved, when it has connected one.
            FiscalReporting::record($sale);

            foreach ($pendingStock as [$pending, $from, $to]) {
                $pending->log(StockMovementKind::Sale, $sale, Carbon::parse($saleDate)->toDateString(), $userId, array_map(
                    fn (SaleItem $item) => ['quantity' => Quantity::subtract(0, $item->quantity), 'stock_in_id' => $item->stock_in_id, 'cost_price' => $item->cost_price, 'line_id' => $item->id],
                    array_slice($createdItems, $from, $to - $from),
                ));
            }

            if ($delivery !== null) {
                SaleDeliveries::save($sale, $delivery);
            }

            if ($services !== []) {
                ServiceLines::record($sale, $saleDate);
            }

            foreach ($redemptions as [$schemeId, $productId, $free, $costValue]) {
                Schemes::redeem($sale, $schemeId, $productId, $free, $costValue);
            }

            // Prescription medicines go in the register: with the register's details, or
            // (a sale made elsewhere) left to fill in from the sale page.
            Prescriptions::syncForSale($sale, $prescription, $userId, $prescription !== null ? 'register' : ($sale->source?->value ?? 'register'));

            $sale->payments()->create(array_merge([
                'shop_id' => $sale->shop_id,
                'user_id' => $userId,
                'amount' => $amountPaid,
                'payment_date' => now()->toDateString(),
            ], SalePaymentMethod::paymentAttributes($paymentMethod, $shopAccountId, $sale->shop_id, $amountPaid)));

            $tradeInValue = $tradeIn !== null ? self::addTradeIn($sale, $tradeIn, $amountPaid, $userId, $saleDate) : 0.0;
            $creditValue = round($storeCredit, 2) > 0 ? self::addStoreCredit($sale, round($storeCredit, 2), $amountPaid + $tradeInValue, $userId) : 0.0;
            // Gift vouchers and deposits (Services group): payments that move no money now.
            $creditValue += $prepaid !== [] ? ServiceLines::applyPrepaid($sale, $prepaid, $amountPaid + $tradeInValue + $creditValue, $userId, $saleDate) : 0.0;
            $creditValue += $loyaltyPoints > 0 ? LoyaltyPoints::redeem($sale, $loyaltyPoints, $userId, $amountPaid + $tradeInValue + $creditValue) : 0.0;

            if ($installments !== []) {
                self::createInstallments($sale, $installments, $amountPaid + $tradeInValue + $creditValue);
            }

            // Retail: points for the customer on what this sale was paid for in money.
            LoyaltyPoints::syncForSale($sale, $userId);

            return $sale;
        });
    }

    /**
     * The customer's used phone as part of the payment: a buyback paid by
     * "trade-in" (no money moves, see Buybacks) and a Trade-in payment row of
     * the same value on this sale. Returns the value.
     *
     * @param  array<string, mixed>  $tradeIn  Buybacks::rules() fields; seller_name defaults to the customer's name
     */
    protected static function addTradeIn(Sale $sale, array $tradeIn, float $amountPaid, ?int $userId, string $saleDate): float
    {
        $value = round((float) ($tradeIn['price'] ?? 0), 2);

        if ($value <= 0) {
            throw ValidationException::withMessages(['tradeIn.price' => 'Enter what the traded-in phone is worth.']);
        }

        if ($value + $amountPaid > (float) $sale->total + 0.009) {
            throw ValidationException::withMessages(['tradeIn.price' => 'The trade-in (Rs '.number_format($value, 2).') and the amount paid can\'t add up to more than the sale (Rs '.number_format((float) $sale->total, 2).'). For a phone worth more, record it on Used Phone Buyback and pay the difference.']);
        }

        $imei = Imei::normalize((string) ($tradeIn['imei'] ?? ''));

        if ($imei !== '' && $sale->items->contains(fn (SaleItem $item) => $item->product_id !== null && Imei::normalize((string) (Product::withoutGlobalScopes()->find($item->product_id)?->details['imei'] ?? '')) === $imei)) {
            throw ValidationException::withMessages(['tradeIn.imei' => 'This IMEI is on a phone in this sale. A phone can\'t be sold and traded in at once.']);
        }

        $shop = Shop::findOrFail($sale->shop_id);

        // A trade-in is a buyback: with the Buyback row off its plan, there's none on a sale either.
        if (! $shop->planAllowsRow(\App\Support\PlanCatalogue::moduleKey(\App\Enums\ShopModule::Buybacks))) {
            throw ValidationException::withMessages(['tradeIn.price' => 'Trade-ins aren’t available on this shop’s plan.']);
        }

        $sellerName = trim((string) ($tradeIn['seller_name'] ?? '')) ?: (string) Customer::withoutGlobalScopes()->whereKey($sale->customer_id)->value('name');

        try {
            $buyback = Buybacks::record($shop, array_merge($tradeIn, [
                'seller_name' => $sellerName !== '' ? $sellerName : 'Walk-in customer',
                'price' => $value,
                'bought_on' => Carbon::parse($saleDate)->toDateString(),
            ]), $userId, null, null, tradeInFor: $sale);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => ['tradeIn.'.$key => $messages])->all());
        }

        $payment = $sale->payments()->create([
            'shop_id' => $sale->shop_id,
            'user_id' => $userId,
            'amount' => $value,
            'payment_date' => now()->toDateString(),
            'payment_method' => SalePaymentMethod::TradeIn->value,
            'shop_account_id' => null,
        ]);

        $buyback->update(['sale_payment_id' => $payment->id]);

        return $value;
    }

    /**
     * @param  list<array{sequence: int, due_date: string, amount: float|string}>  $installments
     */
    /** Part of the sale paid from the customer's store credit: a payment that moves no money. */
    protected static function addStoreCredit(Sale $sale, float $amount, float $alreadyPaid, ?int $userId): float
    {
        if (round($amount + $alreadyPaid, 2) > round((float) $sale->total, 2)) {
            throw ValidationException::withMessages(['storeCredit' => 'Store credit and the amount paid can\'t add up to more than the sale (Rs '.number_format((float) $sale->total, 2).').']);
        }

        $payment = $sale->payments()->create([
            'shop_id' => $sale->shop_id,
            'user_id' => $userId,
            'amount' => $amount,
            'payment_date' => now()->toDateString(),
            'payment_method' => SalePaymentMethod::StoreCredit->value,
        ]);

        StoreCredit::spend($sale, $payment, $amount, $userId);

        return $amount;
    }

    protected static function createInstallments(Sale $sale, array $installments, float $amountPaid): void
    {
        if ($sale->customer_id === null) {
            throw ValidationException::withMessages(['customerId' => 'Choose the customer who is paying in instalments.']);
        }

        $remaining = round((float) $sale->total - $amountPaid, 2);
        $scheduled = round(array_sum(array_map(fn ($row) => (float) $row['amount'], $installments)), 2);

        if ($remaining <= 0 || abs($scheduled - $remaining) > 0.009) {
            throw ValidationException::withMessages(['installmentCount' => 'The instalments (Rs '.number_format($scheduled, 2).') must add up to what is left after the down payment (Rs '.number_format(max(0, $remaining), 2).').']);
        }

        $saleDay = $sale->created_at->toDateString();

        foreach (array_values($installments) as $i => $row) {
            if ((float) $row['amount'] <= 0 || Carbon::parse($row['due_date'])->toDateString() < $saleDay) {
                throw ValidationException::withMessages(['installmentCount' => 'Each instalment needs an amount and a due date on or after the sale date.']);
            }

            $sale->installments()->create([
                'shop_id' => $sale->shop_id,
                'sequence' => $i + 1,
                'due_date' => Carbon::parse($row['due_date'])->toDateString(),
                'amount' => round((float) $row['amount'], 2),
            ]);
        }
    }
}
