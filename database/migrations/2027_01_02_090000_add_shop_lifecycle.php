<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A shop's account status, set by HisabOKitab (App\Actions\ShopLifecycle):
 * inactive (sign-in paused) and closed (everything stopped, waiting to be
 * reopened or purged). Each is a timestamp with who did it, not a status
 * string, so the admin page can say when and by whom.
 *
 * Purging a closed shop keeps HisabOKitab's own billing records: its
 * subscription invoices and payments lose their shop (SET NULL) but keep
 * its name, filled in by App\Actions\DeleteShop just before the shop goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->timestamp('deactivated_at')->nullable()->after('subscription_status');
            $table->foreignId('deactivated_by')->nullable()->after('deactivated_at')->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable()->after('deactivated_by')->index();
            $table->foreignId('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
            $table->string('close_reason', 500)->nullable()->after('closed_by');
        });

        foreach (['subscription_invoices', 'subscription_payments'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['shop_id']);
            });

            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('shop_id')->nullable()->change();
                $table->string('shop_name', 160)->nullable()->after('shop_id');
                $table->foreign('shop_id')->references('id')->on('shops')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Billing rows kept from purged shops have no shop to point at any more.
        foreach (['subscription_payments' => 'cascade', 'subscription_invoices' => 'restrict'] as $name => $onDelete) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['shop_id']);
            });

            \Illuminate\Support\Facades\DB::table($name)->whereNull('shop_id')->delete();

            Schema::table($name, function (Blueprint $table) use ($onDelete) {
                $table->dropColumn('shop_name');
                $table->unsignedBigInteger('shop_id')->nullable(false)->change();
                $table->foreign('shop_id')->references('id')->on('shops')->onDelete($onDelete);
            });
        }

        Schema::table('shops', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropConstrainedForeignId('deactivated_by');
            $table->dropColumn(['deactivated_at', 'closed_at', 'close_reason']);
        });
    }
};
