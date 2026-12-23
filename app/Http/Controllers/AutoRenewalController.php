<?php

namespace App\Http\Controllers;

use App\Actions\AutoRenewals;
use App\Enums\AutoRenewalStatus;
use App\Enums\PaymentGateway;
use App\Models\MembershipAutoRenewal;
use App\Models\PaymentGatewayConnection;
use App\Models\Shop;
use App\Payments\Safepay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Automatic membership renewal through the shop's Safepay account: the
 * member's page (/renew/{reference}) that sends them to Safepay's checkout to
 * approve it, the page Safepay returns them to, and Safepay's webhooks.
 * No login: the reference is the member's private link.
 */
class AutoRenewalController extends Controller
{
    public function show(string $reference): Response
    {
        $renewal = $this->renewal($reference);

        return $this->page($renewal, []);
    }

    public function start(string $reference): RedirectResponse|Response
    {
        $renewal = $this->renewal($reference);

        try {
            return redirect()->away(AutoRenewals::checkoutUrl($renewal));
        } catch (ValidationException $e) {
            return $this->page($renewal, ['error' => collect($e->errors())->flatten()->first()]);
        } catch (RuntimeException $e) {
            Log::warning('Safepay checkout could not start', ['renewal' => $renewal->id, 'error' => $e->getMessage()]);

            return $this->page($renewal, ['error' => 'Safepay could not be reached just now. Please try again in a few minutes, or ask the shop.']);
        }
    }

    public function done(string $reference): Response
    {
        return $this->page($this->renewal($reference), ['returned' => true]);
    }

    /** Safepay's webhook for one shop's connection: verified against that connection's webhook secret. */
    public function webhook(Request $request, int $connection): JsonResponse
    {
        $gateway = PaymentGatewayConnection::withoutGlobalScopes()->where('gateway', PaymentGateway::Safepay->value)->find($connection);
        $raw = (string) $request->getContent();

        if ($gateway === null || ! Safepay::verify($raw, $request->header('X-SFPY-SIGNATURE'), $gateway->credential('webhook_secret'))) {
            return response()->json(['ok' => false], 401);
        }

        $payload = json_decode($raw, true);

        if (! is_array($payload)) {
            return response()->json(['ok' => false], 400);
        }

        return response()->json(['ok' => true, 'result' => AutoRenewals::handle($gateway, $payload)]);
    }

    protected function renewal(string $reference): MembershipAutoRenewal
    {
        $renewal = MembershipAutoRenewal::withoutGlobalScopes()->with(['plan', 'customer', 'connection'])->where('reference', $reference)->firstOrFail();
        $shop = Shop::findOrFail($renewal->shop_id);

        abort_if($shop->isClosed() || ! AutoRenewals::isOn($shop), 404);

        return $renewal->setRelation('shop', $shop);
    }

    /** @param array<string, mixed> $data */
    protected function page(MembershipAutoRenewal $renewal, array $data): Response
    {
        return response()->view('booking.renewal', ['shop' => $renewal->getRelation('shop'), 'renewal' => $renewal,
            'charging' => $renewal->status->charging(), 'stopped' => $renewal->status === AutoRenewalStatus::Stopped] + $data + ['returned' => false, 'error' => null])
            ->withHeaders(['Cache-Control' => 'no-store']);
    }
}
