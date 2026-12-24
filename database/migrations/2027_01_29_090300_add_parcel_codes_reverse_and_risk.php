<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Courier parcels: the receiver's code standing in for the photo at the
 * door; reverse pickups (collected from a shipper's buyer and brought back
 * to the shipper) and the pickup at the buyer's door; and what is needed to
 * flag a receiver whose parcels came back: refusals counted on the parcel
 * and the receiver's address in a form that can be matched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipper_accounts', function (Blueprint $table) {
            $table->boolean('code_replaces_photo')->default(false)->after('otp_required');
        });

        Schema::table('consignments', function (Blueprint $table) {
            $table->boolean('code_replaces_photo')->default(false)->after('otp_required');
            $table->boolean('is_reverse')->default(false)->after('cod_amount');
            $table->unsignedTinyInteger('refusals')->default(0)->after('attempts');
            $table->string('receiver_address_key', 64)->nullable()->after('receiver_phone_normalized');
            $table->index(['shop_id', 'receiver_address_key']);
        });

        Schema::table('pickups', function (Blueprint $table) {
            $table->foreignId('consignment_id')->nullable()->after('customer_id')->constrained()->nullOnDelete();
        });

        // Refusals recorded before: the rider's reason starts with the words the app always uses.
        DB::table('consignments')->whereIn('id', DB::table('run_sheet_items')->where('reason', 'like', 'Refused to take it%')->select('consignment_id'))
            ->update(['refusals' => 1]);

        // The address key, as App\Support\ReceiverRisk::addressKey makes it.
        DB::table('consignments')->select(['id', 'receiver_address', 'city_name'])->orderBy('id')->chunkById(1000, function ($rows) {
            foreach ($rows as $row) {
                $text = mb_strtolower(trim($row->receiver_address.' '.$row->city_name));
                $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';
                $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
                DB::table('consignments')->where('id', $row->id)->update(['receiver_address_key' => mb_strlen($text) >= 8 ? hash('sha256', $text) : null]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('pickups', function (Blueprint $table) {
            $table->dropConstrainedForeignId('consignment_id');
        });

        Schema::table('consignments', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'receiver_address_key']);
            $table->dropColumn(['code_replaces_photo', 'is_reverse', 'refusals', 'receiver_address_key']);
        });

        Schema::table('shipper_accounts', fn (Blueprint $table) => $table->dropColumn('code_replaces_photo'));
    }
};
