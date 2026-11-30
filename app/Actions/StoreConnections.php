<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\Shop;
use App\Models\StoreApiToken;
use App\Models\StoreConnection;
use App\Models\StoreEvent;
use App\Models\StoreProduct;
use App\Support\StoreCallbackGuard;
use App\Support\StoreChanges;
use App\Support\StoreEvents;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Everything an owner does to a connection. Plain token and secret are returned once and never stored. */
class StoreConnections
{
    /** How long the old signing secret keeps working after a new one is made. */
    public const SECRET_OVERLAP_HOURS = 24;

    /** @return array{connection: StoreConnection, token: string, secret: string} */
    public static function create(int $shopId, string $name, ?int $userId): array
    {
        self::assertEnabled($shopId);

        return DB::transaction(function () use ($shopId, $name, $userId) {
            $secret = self::newSecret();

            $connection = StoreConnection::create([
                'shop_id' => $shopId,
                'public_id' => 'chn_'.Str::lower(Str::random(16)),
                'name' => trim($name),
                'signing_secret' => $secret,
                'created_by' => $userId,
            ]);

            return ['connection' => $connection, 'token' => self::issueToken($connection), 'secret' => $secret];
        });
    }

    /** Replaces the connection's token: the old one stops working at once. */
    public static function issueToken(StoreConnection $connection): string
    {
        self::assertNotRemoved($connection);

        return DB::transaction(function () use ($connection) {
            $connection->tokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);

            $plain = 'hok_'.Str::random(40);

            $connection->tokens()->create([
                'token_hash' => StoreApiToken::hash($plain),
                'token_prefix' => substr($plain, 0, 10),
                'scopes' => StoreApiToken::SCOPES,
            ]);

            return $plain;
        });
    }

    /** The old secret stays valid for a while, so the store can switch without losing orders. */
    public static function rotateSecret(StoreConnection $connection): string
    {
        self::assertNotRemoved($connection);

        $secret = self::newSecret();

        $connection->update([
            'previous_signing_secret' => $connection->signing_secret,
            'previous_secret_expires_at' => now()->addHours(self::SECRET_OVERLAP_HOURS),
            'signing_secret' => $secret,
        ]);

        return $secret;
    }

    public static function pause(StoreConnection $connection): void
    {
        self::assertNotRemoved($connection);

        DB::transaction(function () use ($connection) {
            if ($connection->status !== StoreConnection::PAUSED) {
                StoreEvents::record($connection, 'connection.paused');
            }

            $connection->update(['status' => StoreConnection::PAUSED]);
        });
    }

    public static function resume(StoreConnection $connection): void
    {
        self::assertNotRemoved($connection);
        self::assertEnabled($connection->shop_id);

        DB::transaction(function () use ($connection) {
            if ($connection->status !== StoreConnection::ACTIVE) {
                StoreEvents::record($connection, 'connection.resumed');
                StoreChanges::current()->everything($connection);
            }

            $connection->update(['status' => StoreConnection::ACTIVE]);
        });
    }

    /** Ends it for good. The row stays because its orders point at it. Nothing more is sent. */
    public static function remove(StoreConnection $connection): void
    {
        DB::transaction(function () use ($connection) {
            $connection->tokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $connection->update(['status' => StoreConnection::PAUSED, 'removed_at' => now()]);
            StoreEvent::withoutGlobalScopes()->where('store_connection_id', $connection->id)->undelivered()->delete();
            DB::table('store_changes')->where('store_connection_id', $connection->id)->delete();
        });
    }

    /** Where we send events. Setting it for the first time gives the store its first full picture. */
    public static function setCallbackUrl(StoreConnection $connection, ?string $url): void
    {
        self::assertNotRemoved($connection);

        $url = filled($url) ? trim($url) : null;

        app(StoreCallbackGuard::class)->assertAcceptable($url);

        DB::transaction(function () use ($connection, $url) {
            $changed = $connection->callback_url !== $url;

            $connection->update(['callback_url' => $url]);

            if ($url === null) {
                StoreEvent::withoutGlobalScopes()->where('store_connection_id', $connection->id)->undelivered()->delete();
                DB::table('store_changes')->where('store_connection_id', $connection->id)->delete();
            } elseif ($changed) {
                StoreChanges::current()->everything($connection);
            }
        });
    }

    /** $shopAccountId is where this store's prepaid money lands, suggested when accepting an order. */
    public static function updateSettings(StoreConnection $connection, bool $priceSync, int $safetyBuffer, ?int $shopAccountId = null): void
    {
        self::assertNotRemoved($connection);
        $connection->update(['price_sync' => $priceSync, 'safety_buffer' => $safetyBuffer, 'shop_account_id' => $shopAccountId]);
    }

    /** @param  Collection<int, Product>  $products  */
    public static function publish(StoreConnection $connection, Collection $products): void
    {
        self::assertNotRemoved($connection);

        foreach ($products as $product) {
            self::assertSameShop($connection, $product);

            if (($reason = $product->blocksOnlinePublishing()) !== null) {
                throw ValidationException::withMessages(['product' => "{$product->name} can't be published: {$reason}."]);
            }

            StoreProduct::updateOrCreate(
                ['store_connection_id' => $connection->id, 'product_id' => $product->id],
                ['shop_id' => $connection->shop_id, 'published' => true],
            );
        }
    }

    public static function unpublish(StoreConnection $connection, Product $product): void
    {
        self::assertSameShop($connection, $product);

        StoreProduct::where('store_connection_id', $connection->id)
            ->where('product_id', $product->id)
            ->first()
            ?->update(['published' => false]);
    }

    /** The store's own identifier, unique on the connection. Blank clears it. */
    public static function setExternalSku(StoreConnection $connection, Product $product, ?string $sku): void
    {
        self::assertNotRemoved($connection);
        self::assertSameShop($connection, $product);

        $sku = filled($sku) ? trim($sku) : null;

        if ($sku !== null && StoreProduct::where('store_connection_id', $connection->id)->where('external_sku', $sku)->where('product_id', '!=', $product->id)->exists()) {
            throw ValidationException::withMessages(['sku' => "Another product on this connection already uses \"{$sku}\"."]);
        }

        $row = StoreProduct::firstOrNew(
            ['store_connection_id' => $connection->id, 'product_id' => $product->id],
            ['shop_id' => $connection->shop_id, 'published' => false],
        );
        $row->external_sku = $sku;
        $row->save();
    }

    protected static function newSecret(): string
    {
        return 'hoksec_'.Str::random(48);
    }

    /**
     * A food shop's delivery platform connection (Food group P2): the Channel API v1
     * connection as any other, with accepted orders going to the kitchen. It needs the
     * Platforms tool, not the plan's online store.
     *
     * @return array{connection: StoreConnection, token: string, secret: string}
     */
    public static function createForKitchen(int $shopId, string $name, ?int $userId): array
    {
        if (! Shop::findOrFail($shopId)->usesTool(\App\Enums\FoodTool::Platforms)) {
            throw ValidationException::withMessages(['connection' => 'Delivery platforms aren\'t on for this shop.']);
        }

        return DB::transaction(function () use ($shopId, $name, $userId) {
            $secret = self::newSecret();
            $connection = StoreConnection::create(['shop_id' => $shopId, 'public_id' => 'chn_'.Str::lower(Str::random(16)), 'name' => trim($name), 'signing_secret' => $secret, 'created_by' => $userId, 'to_kitchen' => true]);

            return ['connection' => $connection, 'token' => self::issueToken($connection), 'secret' => $secret];
        });
    }

    /** A kitchen connection's own settings: accept by hand within so many minutes, or automatically. */
    public static function updateKitchenSettings(StoreConnection $connection, bool $autoAccept, int $acceptMinutes): void
    {
        if ($acceptMinutes < 1 || $acceptMinutes > 60) {
            throw ValidationException::withMessages(['acceptMinutes' => 'Give 1 to 60 minutes to accept.']);
        }

        $connection->update(['auto_accept' => $autoAccept, 'accept_minutes' => $acceptMinutes]);
    }

    /**
     * The public, read-only feed (and with it the hosted order page's address):
     * on makes a key, off forgets it and closes the order page too.
     */
    public static function setFeed(StoreConnection $connection, bool $on): StoreConnection
    {
        self::assertOwnWebsite($connection);

        $connection->update($on
            ? ['feed_key' => $connection->feed_key ?? self::newFeedKeyValue()]
            : ['feed_key' => null, 'order_page' => false]);
        self::forgetFeed($connection);

        return $connection;
    }

    /** A new key: the old one stops working at once, on the feed and the order page. */
    public static function newFeedKey(StoreConnection $connection): StoreConnection
    {
        self::assertOwnWebsite($connection);

        if ($connection->feed_key === null) {
            throw ValidationException::withMessages(['feed' => 'Turn the public feed on first.']);
        }

        $connection->update(['feed_key' => self::newFeedKeyValue()]);
        self::forgetFeed($connection);

        return $connection;
    }

    /** The hosted order page lives at the feed key's address, so it turns the feed on too. */
    public static function setOrderPage(StoreConnection $connection, bool $on): StoreConnection
    {
        self::assertOwnWebsite($connection);

        $connection->update(['order_page' => $on] + ($on && $connection->feed_key === null ? ['feed_key' => self::newFeedKeyValue()] : []));

        return $connection;
    }

    /** The developer guide's share link: its token, kept until the owner stops sharing. */
    public static function shareGuide(StoreConnection $connection): StoreConnection
    {
        self::assertOwnWebsite($connection);

        if ($connection->guide_token === null) {
            $connection->update(['guide_token' => Str::random(40)]);
        }

        return $connection;
    }

    public static function stopGuide(StoreConnection $connection): StoreConnection
    {
        $connection->update(['guide_token' => null]);

        return $connection;
    }

    protected static function assertOwnWebsite(StoreConnection $connection): void
    {
        self::assertNotRemoved($connection);

        if ($connection->driver !== \App\Enums\StoreDriver::Api || $connection->to_kitchen) {
            throw ValidationException::withMessages(['connection' => 'This is for the shop\'s own website connection.']);
        }
    }

    protected static function newFeedKeyValue(): string
    {
        return 'pub_'.Str::random(32);
    }

    protected static function forgetFeed(StoreConnection $connection): void
    {
        foreach (['menu', 'catalog'] as $kind) {
            \Illuminate\Support\Facades\Cache::forget("website-feed:{$kind}:{$connection->id}");
        }
    }

    protected static function assertEnabled(int $shopId): void
    {
        if (! Shop::whereKey($shopId)->value('online_store_enabled')) {
            throw ValidationException::withMessages(['connection' => 'Online store isn\'t enabled for this shop.']);
        }
    }

    protected static function assertNotRemoved(StoreConnection $connection): void
    {
        if ($connection->removed_at !== null) {
            throw ValidationException::withMessages(['connection' => 'This connection has been removed.']);
        }
    }

    protected static function assertSameShop(StoreConnection $connection, Product $product): void
    {
        if ((int) $product->shop_id !== (int) $connection->shop_id) {
            throw ValidationException::withMessages(['product' => 'That product isn\'t in this shop.']);
        }
    }
}
