<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Enums\QuotationKind;
use App\Enums\QuotationStatus;
use App\Enums\SaleLineKind;
use App\Enums\WholesaleTool;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Project;
use App\Models\Quotation;
use App\Models\Sale;
use App\Models\SalesOrder;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\ForeignMoney;
use App\Support\Quantity;
use App\Support\SalesTax;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quotations and proforma invoices (Company group P1, CompanyTool::Quotations).
 *
 * A quotation moves no stock and no money. Each line is a product from stock
 * (priced as quoted, whatever its list price) or a line quoted by its
 * description (a service, transport, a milestone). While open it can be
 * changed, declined or cancelled; once the customer agrees it becomes:
 * - a sale (toSale): the products leave stock at the quoted prices and the
 *   description lines go on the bill as SaleLineKind::Custom, with the
 *   shop's sales tax, through CreateSale like any bill;
 * - a sales order (toSalesOrder), for a shop that books orders: products only;
 * - a project (toProject, an agency): one milestone per line.
 * Cancelling the sale it became opens it again (billCancelled).
 *
 * A quotation priced in a foreign currency keeps it: as a project it is
 * billed in that currency, and as a sale it is booked in rupees at the rate
 * given when it is accepted, with its foreign total kept beside it to be
 * paid in that currency (ForeignPayments). Like every foreign bill it carries
 * no sales tax. A sales order is in rupees only, so a foreign quotation
 * can't become one.
 */
class Quotations
{
    /**
     * Saves a new quotation, or the lines of an open one.
     *
     * @param  list<array{product_id?: mixed, description?: mixed, quantity?: mixed, unit_price?: mixed, discount?: mixed}>  $lines
     */
    public static function save(
        ?Quotation $quotation, int $shopId, int $customerId, QuotationKind $kind, string $quoteDate, ?string $validUntil, array $lines, float $discount,
        ?string $note, ?string $terms, ?int $userId, ?string $currency = null,
    ): Quotation {
        $foreign = ForeignMoney::currency($currency);
        $customer = Customer::withoutGlobalScopes()->where('shop_id', $shopId)->find($customerId)
            ?? throw ValidationException::withMessages(['customerId' => 'Choose the customer this is for.']);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $quoteDate)) {
            throw ValidationException::withMessages(['quoteDate' => 'Enter the quotation date.']);
        }

        if (filled($validUntil) && $validUntil < $quoteDate) {
            throw ValidationException::withMessages(['validUntil' => 'It can\'t stop being valid before it is dated.']);
        }

        $rows = self::priceLines($shopId, $lines);
        $subtotal = round(array_sum(array_column($rows, 'line_total')), 2);
        $discount = round(max(0.0, $discount), 2);

        if ($discount > $subtotal) {
            throw ValidationException::withMessages(['discount' => 'The discount is more than the quotation.']);
        }

        return DB::transaction(function () use ($quotation, $shopId, $customer, $kind, $quoteDate, $validUntil, $rows, $subtotal, $discount, $note, $terms, $userId, $foreign) {
            $attributes = [
                'customer_id' => $customer->id,
                'kind' => $kind,
                'quote_date' => $quoteDate,
                'valid_until' => filled($validUntil) ? $validUntil : null,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'currency' => $foreign,
                'note' => filled($note) ? mb_substr(trim($note), 0, 2000) : null,
                'terms' => filled($terms) ? mb_substr(trim($terms), 0, 2000) : null,
            ];

            if ($quotation === null) {
                $number = (int) Quotation::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1;
                $quotation = Quotation::create($attributes + ['shop_id' => $shopId, 'number' => $number, 'status' => QuotationStatus::Open, 'user_id' => $userId]);
            } else {
                $quotation = Quotation::withoutGlobalScopes()->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
                self::assertOpen($quotation);
                $quotation->update($attributes);
                $quotation->lines()->delete();
            }

            foreach ($rows as $row) {
                $quotation->lines()->create($row + ['shop_id' => $shopId]);
            }

            return $quotation->fresh('lines');
        });
    }

    /**
     * Blank rows (no product, no description) are dropped. A product line takes
     * the product's name and unit; a description line counts in whole units.
     *
     * @return list<array{product_id: ?int, description: string, quantity: int|float, unit: string, unit_price: float, discount: float, line_total: float}>
     */
    protected static function priceLines(int $shopId, array $lines): array
    {
        $rows = [];

        foreach (array_values($lines) as $i => $line) {
            $productId = filled($line['product_id'] ?? null) ? (int) $line['product_id'] : null;
            $description = mb_substr(trim((string) ($line['description'] ?? '')), 0, 255);

            if ($productId === null && $description === '') {
                continue;
            }

            $key = "lines.{$i}";
            $price = $line['unit_price'] ?? '';

            if (! is_numeric($price) || (float) $price < 0) {
                throw ValidationException::withMessages(["{$key}.unit_price" => 'Enter the price for each line.']);
            }

            if ($productId !== null) {
                $product = Product::withoutGlobalScopes()->where('shop_id', $shopId)->find($productId)
                    ?? throw ValidationException::withMessages(["{$key}.product_id" => 'Choose one of your products.']);
                $product->unit->assertQuantity($line['quantity'] ?? null, "{$key}.quantity", $product->name);
                $quantity = Quantity::normalize($line['quantity']);
                $description = $description !== '' ? $description : $product->name;
                $unit = $product->unit->value;
            } else {
                if (! is_numeric($line['quantity'] ?? null) || (float) $line['quantity'] < 1 || floor((float) $line['quantity']) != (float) $line['quantity']) {
                    throw ValidationException::withMessages(["{$key}.quantity" => 'A line without a product is quoted in whole units (1, 2, 3...).']);
                }

                $quantity = (int) $line['quantity'];
                $unit = 'piece';
            }

            $gross = Quantity::money(round((float) $price, 2), $quantity);
            $discount = round(max(0.0, (float) ($line['discount'] ?? 0)), 2);

            if ($discount > $gross) {
                throw ValidationException::withMessages(["{$key}.discount" => 'The discount on '.$description.' is more than the line.']);
            }

            $rows[] = [
                'product_id' => $productId,
                'description' => $description,
                'quantity' => $quantity,
                'unit' => $unit,
                'unit_price' => round((float) $price, 2),
                'discount' => $discount,
                'line_total' => round($gross - $discount, 2),
            ];
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line to the quotation.']);
        }

        return $rows;
    }

    /**
     * The sales tax the shop's rates put on it today, at the standard rate (how
     * it will be paid isn't known yet), for the printed quotation. None on a
     * foreign one.
     *
     * @return array{tax_amount: float, tax_rate: ?float, tax_inclusive: bool, added: float, total: float}
     */
    public static function totals(Quotation $quotation): array
    {
        $tax = $quotation->currency !== null ? SalesTax::none() : SalesTax::compute(Shop::findOrFail($quotation->shop_id), $quotation->netTotal(), null, null);

        return $tax + ['total' => round($quotation->netTotal() + $tax['added'], 2)];
    }

    public static function decline(Quotation $quotation): void
    {
        self::decide($quotation, QuotationStatus::Declined, []);
    }

    public static function cancel(Quotation $quotation, ?string $reason): void
    {
        self::decide($quotation, QuotationStatus::Cancelled, ['cancel_reason' => filled($reason) ? mb_substr(trim($reason), 0, 255) : null]);
    }

    /**
     * The customer agreed: the quoted lines become a bill (CreateSale), with the
     * shop's sales tax and whatever is paid now. A foreign quotation is billed
     * in rupees at $exchangeRate, without sales tax, and is paid later in its
     * own currency from the bill.
     */
    public static function toSale(
        Quotation $quotation, float $amountPaid, ?string $paymentMethod, ?int $shopAccountId, ?int $userId, mixed $exchangeRate = null,
    ): Sale {
        $rate = $quotation->currency !== null ? ForeignMoney::rate($exchangeRate) : null;

        if ($rate !== null && $amountPaid > 0) {
            throw ValidationException::withMessages(['amountPaid' => 'A bill in '.$quotation->currency->value.' is paid in '
                .$quotation->currency->value.' from the bill once it is made. Leave this empty.']);
        }

        return DB::transaction(function () use ($quotation, $amountPaid, $paymentMethod, $shopAccountId, $userId, $rate) {
            $quotation = self::lockOpen($quotation);
            $rupees = fn (float|string $amount) => $rate !== null ? ForeignMoney::toRupees($amount, $rate) : round((float) $amount, 2);
            $lines = [];
            $custom = [];

            foreach ($quotation->lines as $line) {
                if ($line->isProduct()) {
                    $lines[] = ['product_id' => $line->product_id, 'quantity' => Quantity::normalize($line->quantity),
                        'discount' => $rupees($line->discount), 'custom_price' => $rupees($line->unit_price)];
                } else {
                    $custom[] = ['kind' => SaleLineKind::Custom->value, 'name' => $line->description, 'unit_price' => $rupees($line->unit_price),
                        'quantity' => (int) $line->quantity, 'discount' => $rupees($line->discount)];
                }
            }

            try {
                $sale = CreateSale::handle(
                    lines: $lines,
                    invoiceDiscount: $rupees($quotation->discount),
                    customerId: $quotation->customer_id,
                    userId: $userId,
                    saleDate: BatchExpiry::today(),
                    amountPaid: round(max(0.0, $amountPaid), 2),
                    shopId: $quotation->shop_id,
                    attributes: ['branch_id' => $quotation->branch_id],
                    paymentMethod: $amountPaid > 0 ? $paymentMethod : null,
                    shopAccountId: $amountPaid > 0 ? $shopAccountId : null,
                    services: $custom,
                    salesTax: $rate === null,
                );
            } catch (ValidationException $e) {
                // CreateSale names lines by product; say which quoted product is short.
                throw ValidationException::withMessages(['convert' => collect($e->errors())->flatten()->all()]);
            }

            if (round((float) $sale->total, 2) < round($amountPaid, 2)) {
                throw ValidationException::withMessages(['amountPaid' => 'That is more than the bill (Rs '.number_format((float) $sale->total, 2).').']);
            }

            if ($rate !== null) {
                ForeignPayments::bookBill($sale, $quotation->currency, $rate, $quotation->netTotal());
            }

            $quotation->update(['status' => QuotationStatus::Accepted, 'sale_id' => $sale->id, 'decided_at' => now()]);

            return $sale;
        });
    }

    /** The customer agreed, for delivery later: a sales order booked at the quoted prices (products only). */
    public static function toSalesOrder(Quotation $quotation, ?int $userId): SalesOrder
    {
        if (! Shop::findOrFail($quotation->shop_id)->usesTool(WholesaleTool::SalesOrders)) {
            throw ValidationException::withMessages(['convert' => 'This business doesn\'t book sales orders.']);
        }

        return DB::transaction(function () use ($quotation, $userId) {
            $quotation = self::lockOpen($quotation);

            if ($quotation->currency !== null) {
                throw ValidationException::withMessages(['convert' => 'A sales order is in rupees, and this quotation is in '
                    .$quotation->currency->value.'. Make it a sale instead.']);
            }

            if ($quotation->lines->contains(fn ($line) => ! $line->isProduct())) {
                throw ValidationException::withMessages(['convert' => 'A sales order holds products only, and this quotation has lines without one. Make it a sale instead.']);
            }

            if ((float) $quotation->discount > 0) {
                throw ValidationException::withMessages(['convert' => 'A sales order has no overall discount. Put the discount on the lines, or make it a sale instead.']);
            }

            try {
                $order = SalesOrders::save(null, $quotation->customer_id, $quotation->lines->map(fn ($line) => [
                    'product_id' => $line->product_id,
                    'quantity' => Quantity::normalize($line->quantity),
                    'unit_price' => (float) $line->unit_price,
                    'discount' => (float) $line->discount,
                ])->all(), null, null, 'From '.$quotation->reference(), $userId);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['convert' => collect($e->errors())->flatten()->all()]);
            }

            $quotation->update(['status' => QuotationStatus::Accepted, 'sales_order_id' => $order->id, 'decided_at' => now()]);

            return $order;
        });
    }

    /**
     * An agency's client agreed: a project with one milestone per quoted line,
     * billed as each is reached, in the quotation's currency. $exchangeRate is
     * what a foreign currency is expected to be worth.
     */
    public static function toProject(Quotation $quotation, string $name, ?int $userId, mixed $exchangeRate = null): Project
    {
        if (! Shop::findOrFail($quotation->shop_id)->usesTool(CompanyTool::Projects)) {
            throw ValidationException::withMessages(['convert' => 'This business doesn\'t run projects.']);
        }

        return DB::transaction(function () use ($quotation, $name, $userId, $exchangeRate) {
            $quotation = self::lockOpen($quotation);

            if ((float) $quotation->discount > 0) {
                throw ValidationException::withMessages(['convert' => 'A project is billed by its milestones, so it can\'t carry an overall discount. Put the discount on the lines instead.']);
            }

            $milestones = $quotation->lines->map(fn ($line) => ['title' => $line->description, 'amount' => (float) $line->line_total, 'due_on' => null])->all();
            $project = Projects::create(
                $quotation->shop_id, $quotation->customer_id, filled($name) ? $name : $quotation->reference(), null, null, 'From '.$quotation->reference(),
                $milestones, $userId, $quotation->currency?->value, $exchangeRate,
            );

            $quotation->update(['status' => QuotationStatus::Accepted, 'project_id' => $project->id, 'decided_at' => now()]);

            return $project;
        });
    }

    /** The sale a quotation became was cancelled: the quotation is open again, to be billed or declined. */
    public static function billCancelled(Sale $sale): void
    {
        Quotation::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['status' => QuotationStatus::Open->value, 'sale_id' => null, 'decided_at' => null]);
    }

    protected static function decide(Quotation $quotation, QuotationStatus $status, array $extra): void
    {
        DB::transaction(function () use ($quotation, $status, $extra) {
            $quotation = self::lockOpen($quotation);
            $quotation->update(['status' => $status, 'decided_at' => now()] + $extra);
        });
    }

    protected static function lockOpen(Quotation $quotation): Quotation
    {
        $quotation = Quotation::withoutGlobalScopes()->with('lines')->whereKey($quotation->id)->lockForUpdate()->firstOrFail();
        self::assertOpen($quotation);

        return $quotation;
    }

    protected static function assertOpen(Quotation $quotation): void
    {
        if (! $quotation->isOpen()) {
            throw ValidationException::withMessages(['convert' => 'This quotation is '.mb_strtolower($quotation->status->label()).', so it can\'t be changed.']);
        }
    }
}
