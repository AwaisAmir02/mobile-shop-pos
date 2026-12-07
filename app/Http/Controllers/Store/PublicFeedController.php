<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StoreConnection;
use App\Models\StoreProduct;
use App\Support\ApiShopContext;
use App\Support\StoreAvailability;
use App\Support\StoreCatalog;
use App\Support\WebsiteMenu;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * The public, read-only feed (docs/channel-api-v1.md, "Public feed"): what a
 * website with no backend can show, from its own visitors' browsers. The feed
 * key isn't a secret and opens nothing else: no orders, no customers, no
 * writes. Answers are cached for a minute and callable from any site (CORS);
 * each visitor is rate limited (website-feed).
 */
class PublicFeedController extends Controller
{
    public const CACHE_SECONDS = 60;

    public function menu(string $key): JsonResponse
    {
        return $this->answer($key, 'menu', fn (StoreConnection $connection) => WebsiteMenu::data(Shop::findOrFail($connection->shop_id)));
    }

    public function catalog(string $key): JsonResponse
    {
        return $this->answer($key, 'catalog', fn (StoreConnection $connection) => ['currency' => 'PKR', 'products' => $this->products($connection)]);
    }

    public static function connectionFor(string $key): ?StoreConnection
    {
        $connection = StoreConnection::withoutGlobalScopes()->where('feed_key', $key)->ownWebsite()->first();

        return $connection?->isLive() ? $connection : null;
    }

    protected function answer(string $key, string $kind, callable $build): JsonResponse
    {
        $connection = self::connectionFor($key);

        if ($connection === null) {
            return $this->headers(StoreApiController::error('not_found', 'No feed with that key, or the shop has turned it off.', 404), false);
        }

        $data = Cache::remember("website-feed:{$kind}:{$connection->id}", self::CACHE_SECONDS, fn () => ApiShopContext::current()->run($connection->shop_id, fn () => $build($connection)));

        return $this->headers(response()->json(['data' => $data]), true);
    }

    /** @return list<array<string, mixed>> published products, the shop's own price and what's free to sell */
    protected function products(StoreConnection $connection): array
    {
        $out = [];

        StoreProduct::where('store_connection_id', $connection->id)
            ->where('published', true)
            ->whereHas('product', fn ($product) => $product->publishableOnline())
            ->with(['product.group', 'product.mainCategory'])
            ->chunkById(500, function ($rows) use ($connection, &$out) {
                $rows = $rows->filter(fn (StoreProduct $row) => $row->isOnSale());
                $products = $rows->pluck('product');
                $available = StoreAvailability::for($connection, $products);
                // A website with no backend has no prices of its own: it always gets the shop's.
                $prices = Product::sellingPricesFor($products, \App\Support\BranchStock::onlinePool((int) $connection->shop_id));

                foreach ($rows as $row) {
                    $out[] = ['available' => $available[$row->product_id] ?? 0] + StoreCatalog::productData($row, $prices);
                }
            });

        return $out;
    }

    protected function headers(JsonResponse $response, bool $cacheable): JsonResponse
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
        $response->headers->set('Cache-Control', $cacheable ? 'public, max-age='.self::CACHE_SECONDS : 'no-store');

        return $response;
    }
}
