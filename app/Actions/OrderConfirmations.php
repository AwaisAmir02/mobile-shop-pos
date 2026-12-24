<?php

namespace App\Actions;

use App\Enums\NotificationStatus;
use App\Enums\OnlineTool;
use App\Enums\OrderConfirmationStatus;
use App\Enums\SaleSource;
use App\Enums\StoreOrderStatus;
use App\Models\OrderConfirmation;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StoreOrder;
use App\Services\WhatsApp\CustomerMessenger;
use App\Services\WhatsApp\CustomerNotifications;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Asking the buyer of an online-store order or a social-channel sale to confirm
 * it before it ships (OnlineTool::OrderConfirmations), so a fake or careless
 * cash-on-delivery order is caught before the courier charge.
 *
 * The buyer gets a page (/oc/{token}) with Confirm and Cancel. With WhatsApp
 * messaging connected the link goes out as the approved order_update template;
 * otherwise the shop sends it from its own WhatsApp in one tap. Sending is
 * always a person's choice, never automatic, because each template message is
 * paid for. The buyer's answer is recorded only: rejecting the order or
 * cancelling the sale stays with the shop.
 */
class OrderConfirmations
{
    public static function enabled(Shop $shop): bool
    {
        return $shop->usesTool(OnlineTool::OrderConfirmations);
    }

    /** Social and online-store sales; a store order's sale is asked about on the store order. */
    public static function asksAboutSale(Sale $sale): bool
    {
        return in_array($sale->source, [SaleSource::Social, SaleSource::Online], true) && ! $sale->isCancelled();
    }

    /** The store order a sale was made from, if any: its confirmation lives there. */
    public static function forSale(Sale $sale): StoreOrder|Sale
    {
        return StoreOrder::where('sale_id', $sale->id)->first() ?? $sale;
    }

    public static function find(StoreOrder|Sale $order): ?OrderConfirmation
    {
        return OrderConfirmation::where(self::key($order), $order->id)->first();
    }

    public static function phoneFor(StoreOrder|Sale $order): ?string
    {
        $phone = $order instanceof StoreOrder
            ? $order->customer_phone
            : ($order->delivery?->phone ?? $order->customer?->phone);

        return PhoneNumber::normalize($phone);
    }

    /**
     * Opens (or reopens) the question and sends it by WhatsApp when that's
     * connected. Returns whether WhatsApp took it and, if not, why.
     *
     * @return array{confirmation: OrderConfirmation, sent: bool, error: ?string}
     */
    public static function ask(StoreOrder|Sale $order, ?int $userId, CustomerNotifications $notifications): array
    {
        self::assertAskable($order);
        $phone = self::phoneFor($order) ?? throw ValidationException::withMessages(['confirmation' => 'This order has no valid phone number to ask.']);

        $confirmation = DB::transaction(function () use ($order, $phone, $userId) {
            $confirmation = OrderConfirmation::firstOrNew([self::key($order) => $order->id]);
            $confirmation->fill([
                'shop_id' => $order->shop_id,
                'phone' => $phone,
                'status' => OrderConfirmationStatus::Asked,
                'asked_at' => now(),
                'answered_at' => null,
                'user_id' => $userId,
                'sent_by_whatsapp' => false,
            ]);
            $confirmation->token ??= Str::random(40);
            $confirmation->save();

            return $confirmation;
        });

        $shop = Shop::findOrFail($order->shop_id);

        if (! $shop->whatsapp_messaging_enabled || CustomerMessenger::whatsappConnection($shop->id) === null) {
            return ['confirmation' => $confirmation, 'sent' => false, 'error' => null];
        }

        $notification = $notifications->orderConfirmation($confirmation, self::number($order), self::name($order), self::amount($order), $userId);
        $sent = $notification->status === NotificationStatus::Sent;
        $confirmation->forceFill(['sent_by_whatsapp' => $sent])->save();

        return ['confirmation' => $confirmation, 'sent' => $sent, 'error' => $sent ? null : $notification->error];
    }

    /** The shop sends the link itself: a wa.me address with the message ready. */
    public static function shareUrl(OrderConfirmation $confirmation, StoreOrder|Sale $order): string
    {
        $text = __('whatsapp.order_confirm_ask', [
            'name' => filled(self::name($order)) ? ' '.self::name($order) : '',
            'shop' => Shop::findOrFail($order->shop_id)->invoiceDisplayName(),
            'order' => self::number($order),
            'amount' => CustomerNotifications::money(self::amount($order)),
            'link' => $confirmation->url(),
        ], 'en');

        return 'https://wa.me/'.$confirmation->phone.'?text='.rawurlencode($text);
    }

    /** The buyer's answer from the page. Final once given: a change of mind goes through the shop. */
    public static function answer(OrderConfirmation $confirmation, bool $confirmed): OrderConfirmation
    {
        if ($confirmation->isAnswered()) {
            throw ValidationException::withMessages(['answer' => 'You have already answered. Please contact the shop to change it.']);
        }

        if (self::closed($confirmation)) {
            throw ValidationException::withMessages(['answer' => 'This order is closed.']);
        }

        $confirmation->forceFill([
            'status' => $confirmed ? OrderConfirmationStatus::Confirmed : OrderConfirmationStatus::Cancelled,
            'answered_at' => now(),
        ])->save();

        return $confirmation;
    }

    /** The order was rejected or cancelled by the shop, so there's nothing left to confirm. */
    public static function closed(OrderConfirmation $confirmation): bool
    {
        $order = self::orderOf($confirmation);

        return $order === null || ! self::isOpen($order);
    }

    public static function orderOf(OrderConfirmation $confirmation): StoreOrder|Sale|null
    {
        return $confirmation->store_order_id !== null
            ? StoreOrder::withoutGlobalScopes()->find($confirmation->store_order_id)
            : Sale::withoutGlobalScopes()->find($confirmation->sale_id);
    }

    public static function number(StoreOrder|Sale $order): string
    {
        return $order instanceof StoreOrder ? $order->orderNumber() : $order->invoiceNumber();
    }

    public static function amount(StoreOrder|Sale $order): float
    {
        return $order instanceof StoreOrder
            ? round($order->goodsTotal() + (float) $order->shipping_amount - (float) $order->discount_amount, 2)
            : (float) $order->total;
    }

    protected static function name(StoreOrder|Sale $order): ?string
    {
        return $order instanceof StoreOrder ? $order->customer_name : ($order->delivery?->name ?? $order->customer?->name);
    }

    public static function isOpen(StoreOrder|Sale $order): bool
    {
        return $order instanceof StoreOrder
            ? in_array($order->status, [StoreOrderStatus::Pending, StoreOrderStatus::Accepted], true)
            : ! $order->isCancelled();
    }

    protected static function assertAskable(StoreOrder|Sale $order): void
    {
        abort_unless(self::enabled(Shop::findOrFail($order->shop_id)), 404);

        if (! self::isOpen($order) || ($order instanceof Sale && ! self::asksAboutSale($order))) {
            throw ValidationException::withMessages(['confirmation' => 'Only an open online or social order can be confirmed.']);
        }
    }

    protected static function key(StoreOrder|Sale $order): string
    {
        return $order instanceof StoreOrder ? 'store_order_id' : 'sale_id';
    }
}
