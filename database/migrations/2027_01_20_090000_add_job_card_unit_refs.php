<?php

use App\Models\JobCardItem;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A unit's own number (serial, else chassis, else registration), cleaned up so
 * every job for the same unit can be found with one indexed lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_card_items', function (Blueprint $table) {
            $table->string('unit_ref', 60)->nullable()->after('details');
            $table->index(['shop_id', 'unit_ref']);
        });

        DB::table('job_card_items')->whereNotNull('details')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $ref = JobCardItem::unitRefFrom(json_decode((string) $row->details, true) ?: []);

                if ($ref !== null) {
                    DB::table('job_card_items')->where('id', $row->id)->update(['unit_ref' => $ref]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('job_card_items', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'unit_ref']);
            $table->dropColumn('unit_ref');
        });
    }
};
