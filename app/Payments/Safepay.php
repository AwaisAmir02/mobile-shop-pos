<?php

namespace App\Payments;

use App\Models\MembershipAutoRenewal;
use App\Models\PaymentGatewayConnection;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Safepay Subscriptions, with the shop's own Safepay merchant account (its
 * secret key and webhook secret from the Safepay dashboard). Built from the
 * public docs (safepay-docs.netlify.app, "Subscriptions") and the sfpy-php
 * SDK; not yet tried against a live merchant account.
 *
 * Safepay does the charging: the customer approves a plan (made by the shop
 * in its Safepay dashboard) in Safepay's own checkout, with their card saved
 * there, and Safepay charges it each cycle and retries a failed charge on its
 * own schedule. We only send the customer to that checkout with our reference
 * and hear the outcome by webhook; the money never passes through us.
 *
 * A charge we start ourselves on a saved card without the customer is not in
 * Safepay's public docs (a saved-card payment asks for 3-D Secure each time),
 * which is why the plan's own schedule is used rather than our renewal date.
 *
 * Webhooks: header X-SFPY-SIGNATURE is HMAC-SHA512 (hex) of the raw body with
 * the endpoint's webhook secret.
 */
class Safepay
{
    public const SANDBOX_API = 'https://sandbox.api.getsafepay.com';

    public const LIVE_API = 'https://api.getsafepay.com';

    public const SANDBOX_CHECKOUT = 'https://sandbox.api.getsafepay.com';

    public const LIVE_CHECKOUT = 'https://getsafepay.com';

    public const ENVIRONMENTS = ['production' => 'Live', 'sandbox' => 'Sandbox (test)'];

    public static function isSandbox(PaymentGatewayConnection $connection): bool
    {
        return $connection->credential('environment') === 'sandbox';
    }

    /**
     * A short-lived token that lets the customer's checkout act for the shop.
     * Also how the secret key is checked when the shop connects.
     */
    public static function passportToken(PaymentGatewayConnection $connection): string
    {
        $base = self::isSandbox($connection) ? self::SANDBOX_API : self::LIVE_API;

        try {
            $response = Http::timeout(20)->acceptJson()
                ->withHeaders(['X-SFPY-MERCHANT-SECRET' => (string) $connection->credential('secret_key')])
                ->post($base.'/client/passport/v1/token');
        } catch (Throwable $e) {
            throw new RuntimeException('Safepay could not be reached: '.$e->getMessage());
        }

        $token = $response->json('data');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Safepay refused the secret key ('.$response->status().'). Check it in your Safepay dashboard, under Developer.');
        }

        return $token;
    }

    /** Why Safepay refuses this connection's secret key, or null when it accepts it. */
    public static function keyProblem(PaymentGatewayConnection $connection): ?string
    {
        try {
            self::passportToken($connection);

            return null;
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /** Where the customer approves the plan; Safepay comes back to $doneUrl or $cancelUrl. */
    public static function checkoutUrl(PaymentGatewayConnection $connection, MembershipAutoRenewal $renewal, string $planId, string $doneUrl, string $cancelUrl): string
    {
        $sandbox = self::isSandbox($connection);

        return ($sandbox ? self::SANDBOX_CHECKOUT : self::LIVE_CHECKOUT).'/checkout/auth/login?'.http_build_query([
            'plan_id' => $planId,
            'auth_token' => self::passportToken($connection),
            'env' => $sandbox ? 'sandbox' : 'production',
            'reference' => $renewal->reference,
            'redirect_url' => $doneUrl,
            'cancel_url' => $cancelUrl,
        ]);
    }

    public static function sign(string $rawBody, string $secret): string
    {
        return hash_hmac('sha512', $rawBody, $secret);
    }

    public static function verify(string $rawBody, ?string $signature, ?string $secret): bool
    {
        return $secret !== null && $secret !== '' && $signature !== null && $signature !== ''
            && hash_equals(self::sign($rawBody, $secret), strtolower(trim($signature)));
    }
}
