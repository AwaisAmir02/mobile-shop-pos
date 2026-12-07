<?php

namespace App\Actions;

use App\Enums\CakeOrderStatus;
use App\Enums\SaleLineKind;
use App\Enums\SalePaymentMethod;
use App\Enums\SaleSource;
use App\Models\CakeOrder;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\FoodCharges;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cake pre-orders (Food group P1): taken at the counter or on the phone with
 * the size, flavour, message on the cake and pickup time, and usually an
 * advance. The advance is a customer deposit (CustomerDeposits), money held
 * for the customer, not income yet. On collection the cake is billed as one
 * line through CreateSale and the deposit pays what it can of it, so
 * cancelling that bill gives the deposit back by itself.
 *
 * A cake is made to order, so it has no recipe here: the bakery records what
 * it used through Production or a write-off if it wants that cost tracked.
 */
class CakeOrders
{
    /**
     * @param  array{customer_id: mixed, size: ?string, flavour: ?string, message?: ?string, design_note?: ?string, pickup_at: ?string, price: mixed, deposit?: mixed, payment_method?: ?string, shop_account_id?: mixed}  $data
     */
    public static function book(Shop $shop, array $data, ?int $userId): CakeOrder
    {
        $customer = Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) ($data['customer_id'] ?? 0))
            ?? throw ValidationException::withMessages(['customerId' => 'Choose who the cake is for (their name and mobile).']);

        foreach (['size' => 'Say the size (1 kg, 2 pound, 2 tier).', 'flavour' => 'Say the flavour.'] as $field => $message) {
            if (blank($data[$field] ?? null)) {
                throw ValidationException::withMessages([$field => $message]);
            }
        }

        $pickup = filled($data['pickup_at'] ?? null) ? Carbon::parse($data['pickup_at']) : null;

        if ($pickup === null || $pickup->toDateString() < BatchExpiry::today()) {
            throw ValidationException::withMessages(['pickupAt' => 'Enter when they collect it, today or later.']);
        }

        $price = round((float) ($data['price'] ?? 0), 2);
        $deposit = round((float) ($data['deposit'] ?? 0), 2);

        if ($price <= 0) {
            throw ValidationException::withMessages(['price' => 'Enter the agreed price.']);
        }

        if ($deposit < 0 || $deposit > $price) {
            throw ValidationException::withMessages(['deposit' => 'The advance can\'t be more than the price.']);
        }

        return DB::transaction(function () use ($shop, $customer, $data, $pickup, $price, $deposit, $userId) {
            $number = (int) CakeOrder::withoutGlobalScopes()->where('shop_id', $shop->id)->lockForUpdate()->max('number') + 1;
            $held = $deposit > 0
                ? CustomerDeposits::receive($customer, $deposit, BatchExpiry::today(), $data['payment_method'] ?? SalePaymentMethod::Cash->value, filled($data['shop_account_id'] ?? null) ? (int) $data['shop_account_id'] : null, $userId, note: 'Cake order CK-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT))
                : null;

            return CakeOrder::create([
                'shop_id' => $shop->id,
                'number' => $number,
                'customer_id' => $customer->id,
                'size' => mb_substr(trim((string) $data['size']), 0, 60),
                'flavour' => mb_substr(trim((string) $data['flavour']), 0, 60),
                'message' => filled($data['message'] ?? null) ? mb_substr(trim((string) $data['message']), 0, 120) : null,
                'design_note' => filled($data['design_note'] ?? null) ? mb_substr(trim((string) $data['design_note']), 0, 255) : null,
                'pickup_at' => $pickup,
                'price' => $price,
                'customer_deposit_id' => $held?->id,
                'status' => CakeOrderStatus::Booked,
                'user_id' => $userId,
            ]);
        });
    }

    public static function markReady(CakeOrder $order): void
    {
        if ($order->status !== CakeOrderStatus::Booked) {
            throw ValidationException::withMessages(['cakeOrder' => 'Only a booked cake can be marked ready.']);
        }

        $order->update(['status' => CakeOrderStatus::Ready]);
    }

    /**
     * The customer collects it: billed as one line, the deposit paying what it
     * can, and the rest paid now ($method) or left on their account.
     */
    public static function collect(CakeOrder $order, ?string $method, ?int $shopAccountId, ?float $amountPaid, ?int $userId): Sale
    {
        if (! $order->status->isOpen()) {
            throw ValidationException::withMessages(['cakeOrder' => 'This cake order is '.mb_strtolower($order->status->label()).'.']);
        }

        return DB::transaction(function () use ($order, $method, $shopAccountId, $amountPaid, $userId) {
            $order = CakeOrder::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            // The bill is the price plus any sales tax the shop charges (FoodCharges), at the rate for how the rest is paid.
            $total = round((float) $order->price + FoodCharges::compute($order->shop, null, (float) $order->price, $method, $shopAccountId)['added'], 2);
            $fromDeposit = min($order->depositLeft(), $total);
            $rest = round($total - $fromDeposit, 2);
            $paid = $method === null ? 0.0 : round($amountPaid ?? $rest, 2);

            if ($paid < 0 || $paid > $rest + 0.009) {
                throw ValidationException::withMessages(['amountPaid' => 'Rs '.number_format($rest, 2).' is left to pay after the advance.']);
            }

            $sale = CreateSale::handle(
                lines: [],
                invoiceDiscount: 0,
                customerId: $order->customer_id,
                userId: $userId,
                saleDate: BatchExpiry::today(),
                amountPaid: $paid,
                shopId: $order->shop_id,
                attributes: ['source' => SaleSource::FoodOrder, 'branch_id' => $order->branch_id],
                paymentMethod: $method,
                shopAccountId: $shopAccountId,
                services: [[
                    'kind' => SaleLineKind::Menu->value,
                    'name' => mb_substr('Cake '.$order->reference().': '.$order->size.', '.$order->flavour, 0, 255),
                    'unit_price' => (string) (float) $order->price,
                    'quantity' => 1,
                    'discount' => '0',
                ]],
                prepaid: $fromDeposit > 0 && $order->customer_deposit_id !== null ? [['method' => SalePaymentMethod::Deposit->value, 'id' => $order->customer_deposit_id, 'amount' => $fromDeposit]] : [],
                food: ['order_type' => null, 'tip' => 0, 'tip_employee_id' => null, 'food_order_id' => null],
            );

            $order->update(['status' => CakeOrderStatus::Collected, 'sale_id' => $sale->id]);

            return $sale;
        });
    }

    /** Cancelled before collection. The advance stays with the customer as a deposit, to refund or keep from Customers. */
    public static function cancel(CakeOrder $order, ?string $reason): void
    {
        if (! $order->status->isOpen()) {
            throw ValidationException::withMessages(['cakeOrder' => 'Only a cake not yet collected can be cancelled.']);
        }

        $order->update(['status' => CakeOrderStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => filled($reason) ? mb_substr(trim($reason), 0, 255) : null]);
    }

    /** CancelSale on a collected cake's bill (ServiceLines::cancelWith): it is ready for collection again. */
    public static function billCancelled(Sale $sale): void
    {
        CakeOrder::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['status' => CakeOrderStatus::Ready->value, 'sale_id' => null]);
    }
}
