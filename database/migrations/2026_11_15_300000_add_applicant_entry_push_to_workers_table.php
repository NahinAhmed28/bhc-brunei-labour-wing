<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-worker state of the BHC Brunei -> Applicant Entry half of the two-way sync.
 *
 * - applicant_entry_push_fields: Applicant Entry fields edited here and not yet confirmed by
 *   Applicant Entry (JSON list of names, no values). While a field is listed, incoming Applicant
 *   Entry data does not overwrite it, so an unsent BHC edit is never lost.
 * - applicant_entry_push_status: pending (queued / retrying), synced, failed (see _error).
 *
 * Additive only: no existing column or row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->json('applicant_entry_push_fields')->nullable()->after('applicant_entry_synced_at');
            $table->string('applicant_entry_push_status', 20)->nullable()->index()->after('applicant_entry_push_fields');
            $table->string('applicant_entry_push_error', 500)->nullable()->after('applicant_entry_push_status');
            $table->unsignedInteger('applicant_entry_push_attempts')->default(0)->after('applicant_entry_push_error');
            $table->timestamp('applicant_entry_pushed_at')->nullable()->after('applicant_entry_push_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropIndex(['applicant_entry_push_status']);
            $table->dropColumn(['applicant_entry_push_fields', 'applicant_entry_push_status', 'applicant_entry_push_error', 'applicant_entry_push_attempts', 'applicant_entry_pushed_at']);
        });
    }
};
