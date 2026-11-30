<?php

namespace App\Http\Controllers;

use App\Actions\WebsiteOrders;
use App\Http\Controllers\Store\PublicFeedController;
use App\Models\Shop;
use App\Models\StoreConnection;
use App\Support\ApiShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * The hosted order page (docs/channel-api-v1.md, "Hosted order page"): a
 * page we serve for a shop whose website has no backend. Linked to or
 * embedded in an iframe, no login, cash on delivery, delivery or takeaway.
 * The order lands in the shop's one store-order inbox (WebsiteOrders::place).
 *
 * Stateless, so it works inside another site's frame: no session, no CSRF
 * cookie. Spam is kept out by a per-visitor and per-shop rate limit
 * (website-order), a hidden field a person never fills, and a signed time
 * that must be a few seconds old (a person reads before ordering) and no
 * older than a couple of hours.
 */
class WebsiteOrderController extends Controller
{
    public const MIN_SECONDS = 3;

    public const MAX_SECONDS = 7200;

    public function show(string $key): Response
    {
        $connection = $this->connection($key);
        $shop = Shop::findOrFail($connection->shop_id);
        $issued = now()->timestamp;

        return response()->view('website-order.show', [
            'shop' => $shop,
            'key' => $key,
            'items' => ApiShopContext::current()->run($shop->id, fn () => WebsiteOrders::pageItems($connection)),
            'orderTypes' => WebsiteOrders::pageOrderTypes($shop),
            'isFood' => $shop->isFood(),
            'issued' => $issued,
            'signature' => self::sign($key, $issued),
        ])->withHeaders([
            // Any website may show this page in a frame.
            'Content-Security-Policy' => 'frame-ancestors *',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function order(Request $request, string $key): JsonResponse
    {
        $connection = $this->connection($key);
        $issued = (int) $request->input('issued');
        $age = now()->timestamp - $issued;

        // A bot fills every field and posts at once; a person does neither.
        if (filled($request->input('company')) || ! hash_equals(self::sign($key, $issued), (string) $request->input('signature')) || $age < self::MIN_SECONDS || $age > self::MAX_SECONDS) {
            return response()->json(['ok' => false, 'message' => 'Please refresh the page and try again.'], 422);
        }

        try {
            $order = ApiShopContext::current()->run($connection->shop_id, fn () => WebsiteOrders::place($connection, $request->only(['name', 'phone', 'address', 'order_type', 'note', 'items'])));
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'message' => collect($e->errors())->flatten()->first(), 'field' => array_key_first($e->errors())], 422);
        }

        return response()->json(['ok' => true, 'reference' => $order->external_order_id, 'message' => 'Order sent. The shop will call you to confirm.']);
    }

    public static function sign(string $key, int $issued): string
    {
        return hash_hmac('sha256', 'website-order|'.$key.'|'.$issued, (string) config('app.key'));
    }

    /** Unknown, removed, paused, or the page switched off: not found. */
    protected function connection(string $key): StoreConnection
    {
        $connection = PublicFeedController::connectionFor($key);

        abort_if($connection === null || ! $connection->order_page, 404);

        return $connection;
    }
}
