<?php

namespace App\Actions;

use App\Enums\AutoRenewalStatus;
use App\Enums\MembershipKind;
use App\Enums\SalePaymentMethod;
use App\Enums\ServiceTradeTool;
use App\Models\AutoRenewalCharge;
use App\Models\Customer;
use App\Models\MembershipAutoRenewal;
use App\Models\MembershipPlan;
use App\Models\PaymentGatewayConnection;
use App\Models\Sale;
use App\Models\Shop;
use App\Payments\Safepay;
use App\Support\ApiShopContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Automatic membership renewal (salon, gym, trainer) through the shop's own
 * Safepay account (App\Payments\Safepay). We never hold the money and never
 * start a charge ourselves: the member approves the membership's Safepay plan
 * once, Safepay charges and retries it, and each webhook is recorded here.
 *
 * - A paid charge is a renewal bill exactly as Renew at the counter makes it
 *   (CreateSale with the membership line), paid into the shop account the
 *   Safepay connection lands in; the new membership carries on after the
 *   current one (Memberships::startFor). Each charge counts once.
 * - A failed charge marks the renewal failing; Safepay retries on its own.
 * - Cancelled, ended, paused or unpaid at Safepay stops it here too, and the
 *   member is back on the manual renewal reminder (ServiceReminders), which
 *   skips members whose renewal is still charging.
 */
class AutoRenewals
{
    public const STOP_EVENTS = [
        'subscription.canceled' => 'Cancelled at Safepay',
        'subscription.cancelled' => 'Cancelled at Safepay',
        'subscription.ended' => 'Ended at Safepay',
        'subscription.paused' => 'Paused at Safepay',
        'subscription.unpaid' => 'Unpaid: Safepay\'s retries all failed',
    ];

    public const START_EVENTS = ['subscription.created', 'subscription.resumed', 'subscription.activated'];

    public static function isOn(Shop $shop): bool
    {
        return $shop->usesTool(ServiceTradeTool::AutoRenewal) && $shop->usesTool(ServiceTradeTool::Memberships);
    }

    /** The member's renewal of this membership: the one already set up, or a new link for them to approve. */
    public static function start(Customer $customer, MembershipPlan $plan): MembershipAutoRenewal
    {
        $connection = PaymentGatewayConnection::safepayFor($customer->shop_id)
            ?? throw ValidationException::withMessages(['renewal' => 'Connect your Safepay account first, under Settings → Customer payments.']);

        if ($plan->kind !== MembershipKind::Time || blank($plan->safepay_plan_id)) {
            throw ValidationException::withMessages(['renewal' => 'Give the '.$plan->name.' membership its Safepay plan ID first, on the service menu.']);
        }

        $existing = MembershipAutoRenewal::withoutGlobalScopes()->where('shop_id', $customer->shop_id)->where('customer_id', $customer->id)
            ->where('membership_plan_id', $plan->id)->where('status', '!=', AutoRenewalStatus::Stopped->value)->latest('id')->first();

        if ($existing !== null) {
            return $existing;
        }

        $renewal = new MembershipAutoRenewal([
            'customer_id' => $customer->id,
            'membership_plan_id' => $plan->id,
            'payment_gateway_connection_id' => $connection->id,
        ]);
        $renewal->shop_id = $customer->shop_id;
        $renewal->reference = 'ar_'.Str::random(32);
        $renewal->save();

        return $renewal;
    }

    /** Stops it on our side (the member or shop also cancels it in Safepay, which we can't do for them). */
    public static function stop(MembershipAutoRenewal $renewal, string $reason): void
    {
        $renewal->update(['status' => AutoRenewalStatus::Stopped, 'stopped_reason' => mb_substr($reason, 0, 255)]);
    }

    public static function link(MembershipAutoRenewal $renewal): string
    {
        return route('auto-renew.show', $renewal->reference);
    }

    /** Safepay's checkout for this member's plan. */
    public static function checkoutUrl(MembershipAutoRenewal $renewal): string
    {
        $connection = $renewal->connection;
        $plan = $renewal->plan;

        if ($connection === null || ! $connection->isActive() || $plan === null || blank($plan->safepay_plan_id) || $renewal->status === AutoRenewalStatus::Stopped) {
            throw ValidationException::withMessages(['renewal' => 'This renewal link is no longer active. Please ask the shop for a new one.']);
        }

        return Safepay::checkoutUrl($connection, $renewal, (string) $plan->safepay_plan_id,
            route('auto-renew.done', $renewal->reference), route('auto-renew.show', $renewal->reference));
    }

    /**
     * One verified webhook from the shop's Safepay account. Returns what was done, for the response and tests.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function handle(PaymentGatewayConnection $connection, array $payload): string
    {
        $type = strtolower((string) ($payload['type'] ?? $payload['event'] ?? ''));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $renewal = self::find($connection, $data, $payload);

        if ($renewal === null) {
            return 'ignored: no renewal';
        }

        $subscriptionId = self::subscriptionId($data);

        if ($subscriptionId !== null && $renewal->subscription_id === null) {
            $renewal->subscription_id = $subscriptionId;
        }

        return ApiShopContext::current()->run($renewal->shop_id, function () use ($renewal, $type, $data, $payload) {
            if (in_array($type, self::START_EVENTS, true)) {
                $renewal->fill(['status' => AutoRenewalStatus::Active, 'stopped_reason' => null])->save();

                return 'active';
            }

            if (array_key_exists($type, self::STOP_EVENTS)) {
                $renewal->fill(['status' => AutoRenewalStatus::Stopped, 'stopped_reason' => self::STOP_EVENTS[$type]])->save();

                return 'stopped';
            }

            if ($type === 'subscription.payment.succeeded' || $type === 'subscription.payment.failed') {
                return self::charge($renewal, $type, self::transactionId($data, $payload));
            }

            $renewal->save();

            return 'ignored: '.$type;
        });
    }

    /** Each charge once: a repeated webhook finds its row and does nothing. */
    protected static function charge(MembershipAutoRenewal $renewal, string $type, ?string $transactionId): string
    {
        $succeeded = $type === 'subscription.payment.succeeded';

        if ($transactionId === null) {
            return 'ignored: no transaction id';
        }

        try {
            return DB::transaction(function () use ($renewal, $type, $transactionId, $succeeded) {
                $charge = AutoRenewalCharge::create([
                    'shop_id' => $renewal->shop_id,
                    'membership_auto_renewal_id' => $renewal->id,
                    'transaction_id' => mb_substr($transactionId, 0, 100),
                    'event' => $type,
                    'succeeded' => $succeeded,
                ]);

                if (! $succeeded) {
                    $renewal->fill(['status' => AutoRenewalStatus::Failing, 'failed_charges' => $renewal->failed_charges + 1, 'last_failed_at' => now()])->save();

                    return 'failed';
                }

                $sale = self::renewalSale($renewal);
                $charge->update(['sale_id' => $sale->id]);
                $renewal->connection?->forceFill(['last_paid_at' => now()])->save();
                $renewal->fill(['status' => AutoRenewalStatus::Active, 'failed_charges' => 0, 'last_charged_at' => now(), 'stopped_reason' => null])->save();

                return 'renewed';
            });
        } catch (UniqueConstraintViolationException) {
            return 'duplicate';
        }
    }

    /** The bill Renew makes at the counter, paid into the Safepay connection's shop account. */
    protected static function renewalSale(MembershipAutoRenewal $renewal): Sale
    {
        $plan = $renewal->plan;
        $accountId = $renewal->connection?->shop_account_id;

        return CreateSale::handle(
            lines: [],
            invoiceDiscount: 0,
            customerId: $renewal->customer_id,
            userId: null,
            saleDate: now('Asia/Karachi')->toDateString(),
            amountPaid: (float) $plan->price,
            shopId: $renewal->shop_id,
            paymentMethod: $accountId ? SalePaymentMethod::Account->value : SalePaymentMethod::Cash->value,
            shopAccountId: $accountId,
            services: [['kind' => 'membership', 'membership_plan_id' => $plan->id]],
        );
    }

    /** Whether a member's renewal of this membership is still with Safepay (so no manual reminder). */
    public static function charging(int $customerId, ?int $planId): bool
    {
        return $planId !== null && MembershipAutoRenewal::withoutGlobalScopes()->where('customer_id', $customerId)->where('membership_plan_id', $planId)
            ->whereIn('status', AutoRenewalStatus::chargingValues())->exists();
    }

    /**
     * By our reference first, then by Safepay's subscription id; only in the connection's own shop.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    protected static function find(PaymentGatewayConnection $connection, array $data, array $payload): ?MembershipAutoRenewal
    {
        $query = fn () => MembershipAutoRenewal::withoutGlobalScopes()->with(['plan', 'connection'])->where('shop_id', $connection->shop_id);
        $reference = Arr::first([data_get($data, 'reference'), data_get($data, 'metadata.reference'), data_get($payload, 'reference'),
            data_get($data, 'subscription.reference')], fn ($v) => is_string($v) && $v !== '');

        if ($reference !== null && ($renewal = $query()->where('reference', $reference)->first()) !== null) {
            return $renewal;
        }

        $subscriptionId = self::subscriptionId($data);

        return $subscriptionId !== null ? $query()->where('subscription_id', $subscriptionId)->first() : null;
    }

    /** @param  array<string, mixed>  $data */
    protected static function subscriptionId(array $data): ?string
    {
        $id = Arr::first([data_get($data, 'subscription_id'), data_get($data, 'subscription.id'), data_get($data, 'id')],
            fn ($v) => is_string($v) && str_starts_with($v, 'sub_'));

        return $id !== null ? mb_substr($id, 0, 80) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    protected static function transactionId(array $data, array $payload): ?string
    {
        return Arr::first([data_get($data, 'transaction_id'), data_get($data, 'transaction.token'), data_get($data, 'tracker'),
            data_get($payload, 'id'), data_get($payload, 'event_id')], fn ($v) => is_string($v) && $v !== '');
    }
}
