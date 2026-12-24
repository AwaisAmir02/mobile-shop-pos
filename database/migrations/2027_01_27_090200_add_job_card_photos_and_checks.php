<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A job card's photos (before, after, damage found) on the deliverables disk,
 * its inspection checklist ticked off item by item, and the checklists a shop
 * saved to reuse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_card_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_card_id')->constrained()->cascadeOnDelete();
            $table->string('stage', 10);
            $table->string('path');
            $table->string('file_name', 200);
            $table->unsignedInteger('file_size');
            $table->string('caption', 150)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('job_card_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_card_id')->constrained()->cascadeOnDelete();
            $table->string('label', 150);
            $table->unsignedSmallInteger('position');
            $table->string('result', 10)->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->index(['job_card_id', 'position']);
        });

        Schema::create('checklist_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->json('items');
            $table->timestamps();
            $table->unique(['shop_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checklist_templates');
        Schema::dropIfExists('job_card_checks');
        Schema::dropIfExists('job_card_photos');
    }
};
