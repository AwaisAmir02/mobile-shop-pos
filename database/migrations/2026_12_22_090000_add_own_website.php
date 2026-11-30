<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The shop's own website (docs/channel-api-v1.md, "Your own website"): the
 * menu in the API, add-on choices on order lines, a public read-only feed,
 * the hosted order page and the developer guide's share link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            // Every active item is on the shop's website unless this is on.
            $table->boolean('hidden_from_website')->default(false);
        });

        Schema::table('store_connections', function (Blueprint $table) {
            // Public, read-only: the menu and catalogue feed and the hosted order page. Never an API token.
            $table->string('feed_key', 40)->nullable()->unique();
            $table->boolean('order_page')->default(false);
            // The developer guide's share link for this connection; null when the owner hasn't shared it.
            $table->string('guide_token', 48)->nullable()->unique();
        });

        Schema::table('store_orders', function (Blueprint $table) {
            // Decided when the order arrives: it goes to the kitchen (a food order), not straight to a sale.
            $table->boolean('to_kitchen')->default(false);
            // A website's menu order: delivery or takeaway.
            $table->string('order_type', 20)->nullable();
            // Sent from the developer guide: it can only be rejected.
            $table->boolean('is_test')->default(false);
        });

        Schema::table('store_order_items', function (Blueprint $table) {
            // The add-on choices made on the website, read from GET /menu.
            $table->json('option_ids')->nullable();
        });

        // Orders already held from a kitchen connection keep going to the kitchen.
        DB::table('store_orders')
            ->whereIn('store_connection_id', DB::table('store_connections')->where('to_kitchen', true)->select('id'))
            ->update(['to_kitchen' => true]);

        // Tokens already issued can read the menu too: an additive v1 change.
        DB::table('store_api_tokens')->whereNull('revoked_at')->orderBy('id')->chunkById(500, function ($tokens) {
            foreach ($tokens as $token) {
                $scopes = json_decode((string) $token->scopes, true) ?: [];

                if (! in_array('menu:read', $scopes, true)) {
                    DB::table('store_api_tokens')->where('id', $token->id)->update(['scopes' => json_encode([...$scopes, 'menu:read'])]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('store_order_items', fn (Blueprint $table) => $table->dropColumn('option_ids'));
        Schema::table('store_orders', fn (Blueprint $table) => $table->dropColumn(['to_kitchen', 'order_type', 'is_test']));
        Schema::table('store_connections', function (Blueprint $table) {
            $table->dropUnique(['feed_key']);
            $table->dropUnique(['guide_token']);
            $table->dropColumn(['feed_key', 'order_page', 'guide_token']);
        });
        Schema::table('menu_items', fn (Blueprint $table) => $table->dropColumn('hidden_from_website'));
    }
};
