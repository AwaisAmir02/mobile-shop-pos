<?php

namespace App\Actions;

use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\Shop;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\SubscriptionBillingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * HisabOKitab switching a shop's account status (App\Enums\ShopStatus), Super
 * Admin only. Inactive and closed both sign its users out; closing stops
 * everything else as well (ShopStatus) and is undone by reopen(). Deleting
 * for good is App\Actions\DeleteShop, for a closed shop only.
 */
class ShopLifecycle
{
    public const CLOSE_INVOICE_REASON = 'Shop closed by HisabOKitab';

    public static function deactivate(Shop $shop, User $admin): Shop
    {
        self::guard($admin);

        if ($shop->isClosed()) {
            throw new RuntimeException('This shop is closed. Reopen it first.');
        }

        return self::apply($shop, $admin, ['deactivated_at' => now(), 'deactivated_by' => $admin->id], 'Shop made inactive');
    }

    public static function activate(Shop $shop, User $admin): Shop
    {
        self::guard($admin);

        return self::apply($shop, $admin, ['deactivated_at' => null, 'deactivated_by' => null], 'Shop made active');
    }

    /**
     * Closes the shop. Its unpaid bill is cancelled, so nothing is owed or
     * reminded while closed; a bill with a payment waiting for review is left
     * for the admin to check, since money may have been sent. Stores are told
     * to stop selling (Shop::booted). Whether it was inactive is kept, and
     * comes back with it on reopen.
     */
    public static function close(Shop $shop, User $admin, ?string $reason = null): Shop
    {
        self::guard($admin);

        if ($shop->isClosed()) {
            throw new RuntimeException('This shop is already closed.');
        }

        $reason = filled($reason) ? mb_substr(trim($reason), 0, 500) : null;

        return DB::transaction(function () use ($shop, $admin, $reason) {
            $cancelled = self::cancelOpenInvoices($shop);

            return self::apply($shop, $admin, ['closed_at' => now(), 'closed_by' => $admin->id, 'close_reason' => $reason], 'Shop closed', ['reason' => $reason, 'invoices_cancelled' => $cancelled]);
        });
    }

    /** Back to how it was before closing: active, or still inactive if it was. Billing picks up from today. */
    public static function reopen(Shop $shop, User $admin): Shop
    {
        self::guard($admin);

        if (! $shop->isClosed()) {
            throw new RuntimeException('This shop isn’t closed.');
        }

        return self::apply($shop, $admin, ['closed_at' => null, 'closed_by' => null, 'close_reason' => null], 'Shop reopened');
    }

    /** @return list<string> the numbers of the bills cancelled */
    protected static function cancelOpenInvoices(Shop $shop): array
    {
        $awaitingReview = SubscriptionPayment::where('shop_id', $shop->id)->open()->get()
            ->filter(fn (SubscriptionPayment $payment) => $payment->isAwaitingReview())
            ->pluck('subscription_invoice_id')->all();

        $billing = app(SubscriptionBillingService::class);

        return SubscriptionInvoice::where('shop_id', $shop->id)
            ->where('status', SubscriptionInvoiceStatus::Unpaid->value)
            ->whereNotIn('id', $awaitingReview)
            ->get()
            ->map(function (SubscriptionInvoice $invoice) use ($billing) {
                $billing->cancel($invoice, self::CLOSE_INVOICE_REASON);

                // Its payment, not sent or sent and turned down, would otherwise stay open and ask for this bill again after a reopen.
                SubscriptionPayment::where('subscription_invoice_id', $invoice->id)->open()->update(['status' => SubscriptionPaymentStatus::Cancelled->value]);

                return $invoice->invoice_number;
            })
            ->values()->all();
    }

    protected static function apply(Shop $shop, User $admin, array $changes, string $event, array $context = []): Shop
    {
        $before = $shop->status();
        $shop->forceFill($changes)->save();

        if ($shop->blocksSignIn()) {
            self::signOut($shop);
        }

        Log::info($event, ['shop_id' => $shop->id, 'shop_name' => $shop->name, 'by' => $admin->id, 'from' => $before->value, 'to' => $shop->status()->value, ...$context]);

        return $shop;
    }

    /** Ends every session of the shop's users, so nobody stays signed in on a page already open. */
    public static function signOut(Shop $shop): void
    {
        DB::table('sessions')->whereIn('user_id', User::where('shop_id', $shop->id)->select('id'))->delete();
    }

    protected static function guard(User $admin): void
    {
        if (! $admin->is_super_admin) {
            throw new RuntimeException('Only a Super Admin can change a shop’s status.');
        }
    }
}
