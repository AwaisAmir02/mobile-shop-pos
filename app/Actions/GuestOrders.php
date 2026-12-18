<?php

namespace App\Actions;

use App\Enums\FoodOrderStatus;
use App\Enums\FoodTool;
use App\Models\DiningTable;
use App\Models\FoodOrder;
use App\Models\MenuItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ordering from the table's QR code (Food group P2). The code is the table's
 * own (dining_tables.qr_token); its page needs no login. It takes orders only
 * while staff have the table open (the table has an open food order), so a
 * photo of the code taken home orders nothing. A guest's lines join that
 * order through FoodOrders::addMenuItem, the same add-on rules and prices
 * staff use, and wait for a member of staff to approve them
 * (FoodItemStatus::Pending) unless the shop lets them straight to the
 * kitchen (shops.qr_orders_need_approval). Pay later only: the bill is made
 * by staff as for any order. The guest's cart lives in their browser until
 * they send it, so nothing is stored for a cart that is never sent.
 */
class GuestOrders
{
    public const MAX_LINES = 30;

    public const MAX_EACH = 20;

    public static function tokenFor(DiningTable $table): string
    {
        if (blank($table->qr_token)) {
            $table->forceFill(['qr_token' => Str::random(32)])->save();
        }

        return $table->qr_token;
    }

    /** A new code: the old poster stops working at once. */
    public static function replaceCode(DiningTable $table): string
    {
        $table->forceFill(['qr_token' => Str::random(32)])->save();

        return $table->qr_token;
    }

    /** The table behind a code, if it takes QR orders at all. */
    public static function tableFor(string $token): ?DiningTable
    {
        $table = DiningTable::withoutGlobalScopes()->with('shop')->where('qr_token', $token)->where('is_active', true)->first();

        return $table !== null && $table->shop?->usesTool(FoodTool::QrOrdering) && $table->shop->usesTool(FoodTool::Orders) && $table->shop->servesDineIn() ? $table : null;
    }

    /** The table's open order, the one a guest can add to. */
    public static function openOrder(DiningTable $table): ?FoodOrder
    {
        return FoodOrder::withoutGlobalScopes()->where('dining_table_id', $table->id)->where('status', FoodOrderStatus::Open->value)->latest('id')->first();
    }

    /** @return Collection<int, MenuItem> what a guest can order now */
    public static function menu(DiningTable $table): Collection
    {
        return MenuItem::withoutGlobalScopes()->with(['category' => fn ($q) => $q->withoutGlobalScopes(), 'modifierGroups' => fn ($q) => $q->withoutGlobalScopes(), 'modifierGroups.options' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('shop_id', $table->shop_id)->where('is_active', true)->where('is_available', true)
            ->orderBy('menu_category_id')->orderBy('sort_order')->orderBy('name')->get();
    }

    /**
     * A guest sends their cart: [{menu_item_id, quantity, option_ids, note}].
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{order: FoodOrder, waiting: bool}
     */
    public static function place(DiningTable $table, array $lines): array
    {
        $order = self::openOrder($table);

        if ($order === null) {
            throw ValidationException::withMessages(['order' => 'Ordering opens when staff seat you at this table. Please ask a waiter.']);
        }

        $lines = array_values(array_filter($lines, fn ($line) => is_array($line) && filled($line['menu_item_id'] ?? null)));

        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw ValidationException::withMessages(['items' => 'Add something to your order (up to '.self::MAX_LINES.' items at once).']);
        }

        return DB::transaction(function () use ($order, $lines) {
            foreach ($lines as $line) {
                $quantity = (int) ($line['quantity'] ?? 1);

                if ($quantity < 1 || $quantity > self::MAX_EACH) {
                    throw ValidationException::withMessages(['items' => 'Order 1 to '.self::MAX_EACH.' of each item; ask a waiter for more.']);
                }

                FoodOrders::addMenuItem($order, (int) $line['menu_item_id'], $quantity, array_values(array_filter(array_map('intval', (array) ($line['option_ids'] ?? [])))), isset($line['note']) ? (string) $line['note'] : null, byGuest: true);
            }

            $waiting = (bool) $order->shop->qr_orders_need_approval;

            if (! $waiting) {
                FoodOrders::send($order->fresh());
            }

            return ['order' => $order, 'waiting' => $waiting];
        });
    }
}
