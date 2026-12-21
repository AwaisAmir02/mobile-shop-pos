<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Courier Network N1: parcels moving between a courier's branches. Each
 * branch is a hub; a bag is a sealed sack with one number, opened at the end
 * of its journey; a manifest is one trip from one branch to another, listing
 * the bags and loose parcels on it. And the branch's COD going to head
 * office (cod_remittances), which is where shippers are paid from.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Which branch delivers in this city, and which branch looks after this shipper. Null: the main branch.
        Schema::table('courier_cities', fn (Blueprint $table) => $table->foreignId('branch_id')->nullable()->after('courier_zone_id')->constrained()->nullOnDelete());
        Schema::table('shipper_accounts', fn (Blueprint $table) => $table->foreignId('branch_id')->nullable()->after('customer_id')->constrained()->nullOnDelete());

        Schema::create('courier_bags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('number', 20);
            $table->foreignId('from_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('to_branch_id')->constrained('branches')->restrictOnDelete();
            // Where it is; null while it is on the road.
            $table->foreignId('current_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedBigInteger('courier_manifest_id')->nullable();
            $table->string('seal_number', 40)->nullable();
            $table->string('status', 20)->default('packing');
            // On a trip that was closed without it.
            $table->timestamp('missing_since')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('sealed_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'status']);
        });

        // What went into a bag, and whether it came out. Kept after the bag is emptied.
        Schema::create('courier_bag_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_bag_id')->constrained()->cascadeOnDelete();
            $table->foreignId('consignment_id')->constrained()->cascadeOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->unique(['courier_bag_id', 'consignment_id']);
        });

        Schema::create('courier_manifests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('to_branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('vehicle', 60)->nullable();
            $table->string('driver', 120)->nullable();
            $table->string('driver_phone', 50)->nullable();
            $table->string('status', 20)->default('on_the_way');
            // Every parcel on it, in bags and loose, as it left.
            $table->unsignedInteger('parcel_count')->default(0);
            $table->timestamp('sent_at');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
            $table->index(['shop_id', 'sent_at']);
        });

        Schema::table('courier_bags', fn (Blueprint $table) => $table->foreign('courier_manifest_id')->references('id')->on('courier_manifests')->nullOnDelete());

        // A bag, or a parcel travelling loose: one of the two.
        Schema::create('courier_manifest_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_manifest_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_bag_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('consignment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('received_at')->nullable();
            // Where it turned up: not always the branch it was sent to.
            $table->foreignId('received_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('consignments', function (Blueprint $table) {
            // branch_id is where it was booked. This is where it was last scanned; null: not away from there yet, or on the road.
            $table->foreignId('current_branch_id')->nullable()->after('branch_id')->constrained('branches')->nullOnDelete();
            $table->foreignId('destination_branch_id')->nullable()->after('current_branch_id')->constrained('branches')->nullOnDelete();
            $table->foreignId('courier_bag_id')->nullable()->after('run_sheet_id')->constrained()->nullOnDelete();
            $table->foreignId('courier_manifest_id')->nullable()->after('courier_bag_id')->constrained()->nullOnDelete();
            $table->timestamp('missing_since')->nullable()->after('courier_manifest_id');

            $table->index(['shop_id', 'branch_id', 'status']);
            $table->index(['shop_id', 'current_branch_id', 'status']);
            $table->index(['shop_id', 'destination_branch_id', 'status']);
        });

        // A branch's cash on its way to head office.
        Schema::create('cod_remittances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->date('sent_on');
            // COD of the deposits on it, other cash sent along, and what head office counted.
            $table->decimal('cod_amount', 12, 2);
            $table->decimal('other_amount', 12, 2)->default(0);
            $table->decimal('received_amount', 12, 2)->nullable();
            $table->date('received_on')->nullable();
            // Where head office put it.
            $table->string('payment_method', 20)->nullable();
            $table->foreignId('shop_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->string('status', 20)->default('sent');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        Schema::table('cod_deposits', function (Blueprint $table) {
            // Shippers are paid from head office. False: this cash is still at a branch, or on its way.
            $table->boolean('at_head_office')->default(true)->after('partner_charges');
            $table->foreignId('cod_remittance_id')->nullable()->after('at_head_office')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cod_deposits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cod_remittance_id');
            $table->dropColumn('at_head_office');
        });
        Schema::dropIfExists('cod_remittances');
        Schema::table('consignments', function (Blueprint $table) {
            // The composite indexes back these foreign keys, so the keys go first.
            foreach (['current_branch_id', 'destination_branch_id', 'courier_bag_id', 'courier_manifest_id'] as $column) {
                $table->dropForeign([$column]);
            }

            foreach (['branch_id', 'current_branch_id', 'destination_branch_id'] as $column) {
                $table->dropIndex(['shop_id', $column, 'status']);
            }

            $table->dropColumn(['current_branch_id', 'destination_branch_id', 'courier_bag_id', 'courier_manifest_id', 'missing_since']);
        });
        Schema::dropIfExists('courier_manifest_items');
        Schema::table('courier_bags', fn (Blueprint $table) => $table->dropForeign(['courier_manifest_id']));
        Schema::dropIfExists('courier_manifests');
        Schema::dropIfExists('courier_bag_items');
        Schema::dropIfExists('courier_bags');
        Schema::table('shipper_accounts', fn (Blueprint $table) => $table->dropConstrainedForeignId('branch_id'));
        Schema::table('courier_cities', fn (Blueprint $table) => $table->dropConstrainedForeignId('branch_id'));
    }
};
