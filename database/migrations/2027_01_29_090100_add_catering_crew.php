<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A catering event's staff, the equipment it takes (own or rented) and its timings, for the event sheet (BEO). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catering_event_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('catering_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('role', 60)->nullable();
            $table->string('arrive_at', 5)->nullable();
            $table->decimal('cost', 12, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('catering_event_equipment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('catering_event_id')->constrained()->cascadeOnDelete();
            $table->string('item', 120);
            $table->unsignedInteger('quantity');
            $table->string('source', 10);
            $table->string('supplier', 120)->nullable();
            $table->decimal('cost', 12, 2)->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();
        });

        Schema::table('catering_events', function (Blueprint $table) {
            $table->json('schedule')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('catering_events', fn (Blueprint $table) => $table->dropColumn('schedule'));
        Schema::dropIfExists('catering_event_equipment');
        Schema::dropIfExists('catering_event_staff');
    }
};
