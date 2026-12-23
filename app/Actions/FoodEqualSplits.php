<?php

namespace App\Actions;

use App\Enums\FoodOrderType;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\ShopAccount;
use App\Support\Quantity;
use Illuminate\Validation\ValidationException;

/**
 * Splitting a food bill equally (a table of four paying Rs X each), next to
 * splitting it by items (FoodOrders::bill with a share per person).
 *
 * The order is billed once, through FoodOrders::bill, as one bill with every
 * line on it: its stock and recipes are taken once, its tax worked out once,
 * and the kitchen and food reports keep whole dishes. Only the money is
 * divided: N equal parts, each its own payment with its own way of paying
 * (cash, one of the shop's accounts, or not paid now), the odd paisa on the
 * last part. A part not paid now stays due on the bill, which then needs a
 * customer (or a delivery) as any part-paid food bill does.
 *
 * Sales tax is charged at one rate per bill. When the shop's card rate
 * differs from its cash rate, the parts must all be paid the same kind of
 * way; otherwise split by items, so each share is its own bill at its own
 * rate.
 */
class FoodEqualSplits
{
    public const MAX_PARTS = 20;

    /** "unpaid", "cash" or a shop account id: the values the bill dialog's "Paid by" uses. */
    public const UNPAID = 'unpaid';

    public const CASH = 'cash';

    /**
     * The bill's figures (FoodOrders::preview) and what each part pays.
     *
     * @param  list<string>  $methods  one per part
     * @return array<string, mixed> preview figures + parts (list of amounts)
     */
    public static function preview(FoodOrder $order, int $parts, float $discount, float $tip, array $methods): array
    {
        [$method, $accountId] = self::taxBasis($methods);
        $figures = FoodOrders::preview($order, self::everything($order), $discount, $tip, $method, $accountId, $order->order_type === FoodOrderType::Delivery, true);

        return $figures + ['parts' => self::amounts($figures['due'], max(1, $parts))];
    }

    /**
     * Bills the order as one bill paid in $parts equal parts.
     *
     * @param  list<string>  $methods  one per part: "cash", a shop account id, or "unpaid"
     */
    public static function bill(FoodOrder $order, int $parts, array $methods, float $discount, float $tip, ?int $userId): Sale
    {
        if ($parts < 2 || $parts > self::MAX_PARTS) {
            throw ValidationException::withMessages(['equal.parts' => 'Split between 2 and '.self::MAX_PARTS.' people.']);
        }

        $methods = array_values(array_map('strval', $methods));

        if (count($methods) !== $parts) {
            throw ValidationException::withMessages(['equal.parts' => 'Choose how each part is paid.']);
        }

        $shop = Shop::findOrFail($order->shop_id);
        $accounts = ShopAccount::withoutGlobalScopes()->where('shop_id', $shop->id)->pluck('id')->map(fn ($id) => (string) $id)->all();

        foreach ($methods as $i => $method) {
            if (! in_array($method, [self::CASH, self::UNPAID], true) && ! in_array($method, $accounts, true)) {
                throw ValidationException::withMessages(["equal.methods.{$i}" => 'Choose how part '.($i + 1).' is paid.']);
            }
        }

        self::assertOneTaxRate($shop, $methods);
        $amounts = self::preview($order, $parts, $discount, $tip, $methods)['parts'];
        $paid = [];

        foreach ($methods as $i => $method) {
            if ($method !== self::UNPAID && $amounts[$i] > 0) {
                $paid[] = ['payment_method' => $method === self::CASH ? 'cash' : 'account', 'shop_account_id' => $method === self::CASH ? null : (int) $method, 'amount' => $amounts[$i]];
            }
        }

        $first = array_shift($paid);

        return FoodOrders::bill($order, [[
            'quantities' => self::everything($order),
            'discount' => $discount,
            'tip' => $tip,
            'payment_method' => $first['payment_method'] ?? null,
            'shop_account_id' => $first['shop_account_id'] ?? null,
            'amount_paid' => $first['amount'] ?? null,
            'more_payments' => $paid,
        ]], $userId)[0];
    }

    /**
     * $due in $parts equal parts to the paisa, the remainder on the last.
     *
     * @return list<float>
     */
    public static function amounts(float $due, int $parts): array
    {
        $paisa = (int) round($due * 100);
        $each = intdiv($paisa, $parts);
        $amounts = array_fill(0, $parts, round($each / 100, 2));
        $amounts[$parts - 1] = round(($paisa - $each * ($parts - 1)) / 100, 2);

        return $amounts;
    }

    /** Every line still to bill, in full: the one share an equal split bills. */
    public static function everything(FoodOrder $order): array
    {
        return FoodOrderItem::withoutGlobalScopes()->where('food_order_id', $order->id)->whereNull('sale_id')->get()
            ->filter(fn (FoodOrderItem $line) => $line->status->isBillable())
            ->mapWithKeys(fn (FoodOrderItem $line) => [$line->id => (string) Quantity::plain($line->quantity)])
            ->all();
    }

    /** With a separate card rate, every part paid the same kind of way (all into accounts, or none). */
    public static function assertOneTaxRate(Shop $shop, array $methods): void
    {
        $kinds = array_unique(array_map(fn (string $m) => $m === self::CASH || $m === self::UNPAID ? 'cash' : 'account', $methods));

        if (count($kinds) > 1 && $shop->sales_tax_enabled && round((float) $shop->sales_tax_card_rate, 2) !== round((float) $shop->sales_tax_rate, 2)) {
            throw ValidationException::withMessages(['equal.parts' => 'Card and cash have different tax rates, so one bill can\'t take both. Pay every part the same way, or split by items.']);
        }
    }

    /**
     * The way of paying the bill's tax rate follows: the first part paid
     * into an account, else cash (assertOneTaxRate keeps the parts to one
     * kind whenever the kinds' rates differ).
     *
     * @return array{0: ?string, 1: ?int}
     */
    protected static function taxBasis(array $methods): array
    {
        foreach ($methods as $method) {
            if (ctype_digit((string) $method)) {
                return [null, (int) $method];
            }
        }

        return [in_array(self::CASH, $methods, true) ? 'cash' : null, null];
    }
}
