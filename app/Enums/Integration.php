<?php

namespace App\Enums;

use App\Actions\DarazImports;
use App\Models\CourierConnection;
use App\Models\Shop;
use App\Models\ShopChannelConnection;
use App\Models\StoreConnection;
use App\Models\User;

/**
 * An outside service a screen can't work without: what "connected" means for
 * it, and where in Settings › Integrations it gets connected. Used by the
 * screens that wait on one (x-ui.connect-first), so each asks the same
 * question the Integrations page itself answers.
 */
enum Integration: string
{
    case WhatsApp = 'whatsapp';
    case OnlineStore = 'online-store';
    case Couriers = 'couriers';
    case MetaAds = 'ads';
    /** By Seller Center file (App\Actions\DarazImports): connecting it is switching it on. */
    case Daraz = 'daraz';

    /** The thing to connect, as it reads mid-sentence. */
    public function label(): string
    {
        return match ($this) {
            self::WhatsApp => 'WhatsApp',
            self::OnlineStore => 'your online store',
            self::Couriers => 'a courier account',
            self::MetaAds => 'your Meta ad account',
            self::Daraz => 'Daraz',
        };
    }

    public function connectLabel(): string
    {
        return match ($this) {
            self::WhatsApp => 'Connect WhatsApp',
            self::OnlineStore => 'Connect your store',
            self::Couriers => 'Connect a courier',
            self::MetaAds => 'Connect ad account',
            self::Daraz => 'Connect Daraz',
        };
    }

    /** Where the button goes: the Settings › Integrations sub-tab (its section) for this one. */
    public function connectUrl(): string
    {
        return route('settings.index', ['tab' => 'integrations', 'section' => $this->value]);
    }

    /** The breadcrumb under the button, matching the Integrations sub-tab's own name. */
    public function settingsPath(): string
    {
        return 'Settings › Integrations › '.match ($this) {
            self::WhatsApp => 'WhatsApp',
            self::OnlineStore => 'Online Store',
            self::Couriers => 'Couriers',
            self::MetaAds => 'Meta Ad Account',
            self::Daraz => 'Daraz',
        };
    }

    /**
     * The shop has it switched on, so Settings › Integrations shows its
     * sub-tab (the same flags that page reads).
     */
    public function availableTo(Shop $shop): bool
    {
        return match ($this) {
            self::WhatsApp => $shop->usesWhatsApp(),
            self::OnlineStore => (bool) $shop->online_store_enabled,
            self::Couriers => (bool) $shop->couriers_enabled,
            self::MetaAds => (bool) $shop->ads_enabled,
            self::Daraz => $shop->usesTool(OnlineTool::Marketplace),
        };
    }

    /** This person can follow the button: the sub-tab exists and they may open it. */
    public function connectableBy(User $user): bool
    {
        return $user->shop !== null
            && $this->availableTo($user->shop)
            && $user->hasAccessTo('settings-integrations');
    }

    public function isConnected(Shop $shop): bool
    {
        return match ($this) {
            self::WhatsApp => ShopChannelConnection::activeFor($shop->id, ChannelProvider::WhatsApp) !== null,
            self::MetaAds => ShopChannelConnection::activeFor($shop->id, ChannelProvider::MetaAds) !== null,
            self::Daraz => DarazImports::existing($shop)?->connected_at !== null,
            self::Couriers => CourierConnection::withoutGlobalScopes()
                ->where('shop_id', $shop->id)
                ->where('status', ConnectionStatus::Connected->value)
                ->exists(),
            // The shop's own website or app (an API connection), or a Shopify or WooCommerce
            // store once its connect step finished. Not a delivery app's kitchen connection
            // (Platform Orders) and not Daraz's files (the Daraz screen): neither feeds this one.
            self::OnlineStore => StoreConnection::withoutGlobalScopes()
                ->where('shop_id', $shop->id)
                ->whereNull('removed_at')
                ->where('to_kitchen', false)
                ->where('driver', '!=', StoreDriver::Daraz->value)
                ->where(fn ($q) => $q->where('driver', StoreDriver::Api->value)->orWhereNotNull('connected_at'))
                ->exists(),
        };
    }
}
