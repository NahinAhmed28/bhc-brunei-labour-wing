<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Field-level edit history for workers: one row per changed field, shown on the worker view page.
 *
 * Every row of one save shares audit_log_id, so the audit trail entry and the field rows can be
 * matched. worker_status_histories is left as it is (it only ever held status fields, as strings).
 *
 * Additive only: no existing table, column or row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('worker_change_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->foreignId('audit_log_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action');
            $table->string('field');
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamps();
            $table->index(['worker_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_change_histories');
    }
};
