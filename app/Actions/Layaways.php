<?php

namespace App\Actions;

use App\Enums\LayawayStatus;
use App\Enums\SalePaymentMethod;
use App\Models\Customer;
use App\Models\CustomerDeposit;
use App\Models\Layaway;
use App\Models\Product;
use App\Models\Sale;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\BranchStock;
use App\Support\Quantity;
use App\Support\StockAvailability;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Layaway (RetailTool::Layaway): items put aside for a customer against one or
 * more deposits (CustomerDeposits, tied by layaway_id), picked up and billed
 * later. Nothing leaves stock until the pickup bill; until then the items are
 * held from the register like an open order's (StockAvailability). The
 * deposits stay the customer's money: the pickup bill uses them, and if the
 * layaway is let go the shop refunds them or keeps them.
 */
class Layaways
{
    /**
     * @param  list<array{product_id: int|string, quantity: mixed, unit_price?: mixed}>  $lines  unit_price: the price agreed, else the product's
     */
    public static function create(
        Customer $customer,
        array $lines,
        ?string $holdUntil,
        ?string $note,
        float $deposit,
        ?string $method,
        ?int $shopAccountId,
        ?int $userId,
    ): Layaway {
        $lines = array_values(array_filter($lines, fn (array $line) => ! empty($line['product_id'])));

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add the items to put aside.']);
        }

        if ($holdUntil !== null && $holdUntil < BatchExpiry::today()) {
            throw ValidationException::withMessages(['holdUntil' => 'Hold until today or later.']);
        }

        return DB::transaction(function () use ($customer, $lines, $holdUntil, $note, $deposit, $method, $shopAccountId, $userId) {
            $branchId = BranchContext::current()->recordingBranchIdFor((int) $customer->shop_id);
            $products = Product::withoutGlobalScopes()->where('shop_id', $customer->shop_id)
                ->whereIn('id', array_map(fn (array $line) => (int) $line['product_id'], $lines))
                ->get()->keyBy('id');
            $rows = [];

            foreach ($lines as $i => $line) {
                $product = $products[(int) $line['product_id']] ?? null;

                if ($product === null) {
                    throw ValidationException::withMessages(["lines.{$i}.product_id" => 'Choose one of your products.']);
                }

                $product->unit->assertQuantity($line['quantity'] ?? null, "lines.{$i}.quantity", $product->name);
                $price = isset($line['unit_price']) && $line['unit_price'] !== '' ? $line['unit_price'] : $product->price;

                if (! is_numeric($price) || (float) $price < 0) {
                    throw ValidationException::withMessages(["lines.{$i}.unit_price" => 'Enter the price agreed for '.$product->name.'.']);
                }

                $rows[] = ['product' => $product, 'quantity' => Quantity::normalize($line['quantity']), 'price' => round((float) $price, 2)];
            }

            // Only what's free: in stock, and not held for an order or put aside for someone else.
            self::assertFree($rows, (int) $customer->shop_id, $branchId);

            $layaway = Layaway::create([
                'shop_id' => $customer->shop_id,
                'branch_id' => $branchId,
                'customer_id' => $customer->id,
                'status' => LayawayStatus::Open,
                'hold_until' => $holdUntil,
                'note' => filled($note) ? mb_substr(trim($note), 0, 255) : null,
                'user_id' => $userId,
            ]);

            foreach ($rows as $row) {
                $layaway->lines()->create([
                    'shop_id' => $customer->shop_id,
                    'product_id' => $row['product']->id,
                    'product_name' => $row['product']->name,
                    'quantity' => $row['quantity'],
                    'unit_price' => $row['price'],
                ]);
            }

            if ($deposit > 0) {
                self::addDeposit($layaway, $deposit, $method, $shopAccountId, $userId);
            }

            return $layaway;
        });
    }

    /** Another payment towards it, kept as a deposit until pickup. */
    public static function addDeposit(Layaway $layaway, float $amount, ?string $method, ?int $shopAccountId, ?int $userId): CustomerDeposit
    {
        if (! $layaway->isOpen()) {
            throw ValidationException::withMessages(['depositAmount' => 'This layaway is '.mb_strtolower($layaway->status->label()).'.']);
        }

        $total = $layaway->loadMissing('lines', 'deposits')->total();

        if (round($layaway->deposited() + $amount, 2) > $total + 0.009) {
            throw ValidationException::withMessages(['depositAmount' => 'Only Rs '.number_format(max(0, $total - $layaway->deposited()), 2).' is left to pay.']);
        }

        return CustomerDeposits::receive(
            customer: $layaway->customer,
            amount: $amount,
            date: BatchExpiry::today(),
            method: $method,
            shopAccountId: $shopAccountId,
            userId: $userId,
            note: 'Layaway '.$layaway->reference(),
            layaway: $layaway,
        );
    }

    /**
     * Picked up: the items billed at the prices agreed, the deposits used on
     * the bill, and the rest paid now or left on the customer's account.
     */
    public static function pickUp(Layaway $layaway, float $amountPaid, ?string $method, ?int $shopAccountId, ?int $userId): Sale
    {
        return DB::transaction(function () use ($layaway, $amountPaid, $method, $shopAccountId, $userId) {
            $layaway = self::lockOpen($layaway)->load('lines', 'deposits');
            $balance = round($layaway->total() - $layaway->deposited(), 2);
            $paid = $method === null ? 0.0 : round($amountPaid, 2);

            if ($paid < 0 || $paid > $balance + 0.009) {
                throw ValidationException::withMessages(['amountPaid' => 'Rs '.number_format(max(0, $balance), 2).' is left after the deposits.']);
            }

            $prepaid = $layaway->deposits
                ->map(fn (CustomerDeposit $deposit) => ['method' => SalePaymentMethod::Deposit->value, 'id' => $deposit->id, 'amount' => $deposit->remaining()])
                ->filter(fn (array $part) => $part['amount'] > 0)
                ->values()->all();

            $sale = CreateSale::handle(
                lines: $layaway->lines->map(fn ($line) => [
                    'product_id' => $line->product_id,
                    'quantity' => $line->quantity,
                    'discount' => 0,
                    'custom_price' => (float) $line->unit_price,
                ])->all(),
                invoiceDiscount: 0,
                customerId: $layaway->customer_id,
                userId: $userId,
                saleDate: BatchExpiry::today(),
                amountPaid: $paid,
                shopId: $layaway->shop_id,
                attributes: ['branch_id' => $layaway->branch_id],
                paymentMethod: $paid > 0 ? $method : null,
                shopAccountId: $paid > 0 ? $shopAccountId : null,
                prepaid: $prepaid,
            );

            $layaway->update(['status' => LayawayStatus::Collected, 'collected_at' => now(), 'sale_id' => $sale->id]);

            return $sale;
        });
    }

    /**
     * Let go: the items are free to sell again, and what the deposits still
     * hold is refunded or kept by the shop.
     */
    public static function cancel(Layaway $layaway, bool $keepDeposits, ?string $refundMethod, ?int $refundAccountId): void
    {
        DB::transaction(function () use ($layaway, $keepDeposits, $refundMethod, $refundAccountId) {
            $layaway = self::lockOpen($layaway)->load('deposits');
            $today = BatchExpiry::today();

            foreach ($layaway->deposits as $deposit) {
                if ($deposit->remaining() <= 0) {
                    continue;
                }

                $keepDeposits
                    ? CustomerDeposits::forfeit($deposit, $today)
                    : CustomerDeposits::refund($deposit, $deposit->remaining(), $today, $refundMethod, $refundAccountId);
            }

            $layaway->update(['status' => LayawayStatus::Cancelled, 'cancelled_at' => now()]);
        });
    }

    /** CancelSale on a pickup bill (ServiceLines::cancelWith): held again, its deposits back on it. */
    public static function billCancelled(Sale $sale): void
    {
        Layaway::withoutGlobalScopes()->where('sale_id', $sale->id)->update([
            'status' => LayawayStatus::Open->value,
            'sale_id' => null,
            'collected_at' => null,
        ]);
    }

    /** @param  list<array{product: Product, quantity: int|float|string}>  $rows */
    protected static function assertFree(array $rows, int $shopId, ?int $branchId): void
    {
        $wanted = [];

        foreach ($rows as $row) {
            $wanted[$row['product']->id] = Quantity::add($wanted[$row['product']->id] ?? 0, $row['quantity']);
        }

        $products = collect(array_column($rows, 'product'))->unique('id')->values();
        $free = StockAvailability::free($products, pool: BranchStock::pool($shopId, $branchId));

        foreach ($products as $product) {
            if (Quantity::compare($free[$product->id] ?? 0, $wanted[$product->id]) < 0) {
                throw ValidationException::withMessages([
                    'lines' => 'Only '.$product->unit->amount($free[$product->id] ?? 0).' of '.$product->name.' is free to put aside.',
                ]);
            }
        }
    }

    protected static function lockOpen(Layaway $layaway): Layaway
    {
        $layaway = Layaway::withoutGlobalScopes()->whereKey($layaway->id)->lockForUpdate()->firstOrFail();

        if (! $layaway->isOpen()) {
            throw ValidationException::withMessages(['layaway' => 'This layaway is '.mb_strtolower($layaway->status->label()).'.']);
        }

        return $layaway;
    }
}
