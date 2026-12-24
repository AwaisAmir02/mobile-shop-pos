<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A buyer's confirmation of an online-store order or a social-channel sale:
 * the page link the shop sent, and whether the buyer confirmed or cancelled.
 * One row per order; asking again reuses it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_order_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->string('phone', 20);
            $table->string('token', 40)->unique();
            $table->string('status', 12);
            $table->boolean('sent_by_whatsapp')->default(false);
            $table->timestamp('asked_at');
            $table->timestamp('answered_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_confirmations');
    }
};
