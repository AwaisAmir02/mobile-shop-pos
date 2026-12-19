<?php

namespace App\Http\Controllers;

use App\Actions\WebsiteOrders;
use App\Models\Shop;
use App\Models\StoreConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The developer guide's share link (docs/channel-api-v1.md, "Your own
 * website"): one page the owner sends to whoever builds their website, with
 * this connection's id, feed and order page filled in, copy-paste snippets
 * and a button that sends a test order. It never shows the API token or the
 * signing secret: the owner hands those over themselves. The owner can stop
 * sharing, and the link then stops working.
 */
class DeveloperGuideController extends Controller
{
    public function show(string $token): View
    {
        $connection = $this->connection($token);
        $shop = Shop::findOrFail($connection->shop_id);

        return view('developers.website', [
            'shop' => $shop,
            'connection' => $connection,
            'token' => $token,
            'isFood' => $shop->isFood(),
            'apiBase' => url('/api/channel/v1'),
            'webhookUrl' => route('store-webhook.receive', $connection->public_id),
            'feed' => $connection->feed_key === null ? null : [
                'menu' => route('website-feed.menu', $connection->feed_key),
                'catalog' => route('website-feed.catalog', $connection->feed_key),
            ],
            'orderPage' => $connection->feed_key !== null && $connection->order_page ? route('website-order.show', $connection->feed_key) : null,
        ]);
    }

    public function testOrder(string $token): JsonResponse
    {
        try {
            $order = WebsiteOrders::sendTest($this->connection($token));
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        }

        return response()->json(['ok' => true, 'message' => 'Test order '.$order->external_order_id.' sent. It is waiting in the shop\'s Online Store Orders; once they reject it, your callback gets order.rejected.']);
    }

    protected function connection(string $token): StoreConnection
    {
        $connection = StoreConnection::withoutGlobalScopes()->where('guide_token', $token)->ownWebsite()->first() ?? abort(404);

        Shop::abortIfClosed($connection->shop_id);

        return $connection;
    }
}
