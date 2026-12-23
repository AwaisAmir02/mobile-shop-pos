<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The access log: who viewed, printed, changed or shared a sensitive record,
 * and when (App\Support\AuditTrail). Append-only: rows are never updated or
 * deleted by the app; they go only with their shop.
 *
 * subject is the record touched; about is the person it is about (a patient),
 * so one person's whole trail is one indexed query. Both types are
 * App\Enums\AuditSubject values, not class names.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // Null when it wasn't a signed-in user: the patient on their own link.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Who it was, as shown then: kept even if the user is later removed.
            $table->string('actor', 100);
            $table->string('action', 20);
            $table->string('subject_type', 30);
            $table->unsignedBigInteger('subject_id');
            $table->string('about_type', 30)->nullable();
            $table->unsignedBigInteger('about_id')->nullable();
            $table->string('detail', 150)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['shop_id', 'about_type', 'about_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_logs');
    }
};
