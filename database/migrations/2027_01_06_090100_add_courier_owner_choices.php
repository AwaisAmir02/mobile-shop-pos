<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A local courier's own switches for the shipper portal and API (off), and the branch a network's partner couriers pay COD to (empty: head office). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->boolean('shipper_portal_enabled')->default(false)->after('enquiries_enabled');
            $table->boolean('shipper_api_enabled')->default(false)->after('shipper_portal_enabled');
        });

        Schema::table('courier_settings', fn (Blueprint $table) => $table->foreignId('partner_cod_branch_id')->nullable()->after('cod_tax_rate')->constrained('branches')->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('courier_settings', fn (Blueprint $table) => $table->dropConstrainedForeignId('partner_cod_branch_id'));
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['shipper_portal_enabled', 'shipper_api_enabled']));
    }
};
