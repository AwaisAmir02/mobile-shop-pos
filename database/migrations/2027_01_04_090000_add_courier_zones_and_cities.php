<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Courier & Logistics C0: where a courier delivers. A zone is a price area
 * (its rate cards price per zone); a city, or an area of the courier's own
 * city, belongs to one zone and says who delivers there: its own riders, or
 * a partner courier it hands the parcel to (App\Enums\CityDelivery).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courier_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('courier_cities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_zone_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('delivery', 10)->default('own');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_cities');
        Schema::dropIfExists('courier_zones');
    }
};
