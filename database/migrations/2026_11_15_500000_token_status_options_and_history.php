<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Token statuses, as agreed with the user (2026-11-15):
 * - Send to BOESL (boesl_status): pending (initial), sent, rejected, returned. "not-required" is gone.
 *   Existing "submitted" becomes "sent".
 * - Token status (file_status): pending (initial), approved, rejected, returned (rejected/returned need a
 *   note). Existing "active"/"on-hold" become "pending" and "completed" becomes "approved". "cancelled" stays,
 *   set only by the super-admin Cancel action.
 * - token_status_histories: every change of either status, with who, when and the note. Shown to everyone
 *   on the token page, like the file transfer history.
 *
 * down() maps the values back (sent->submitted, pending->active, approved->completed; new rejected/returned
 * token statuses -> active) and drops the history table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('token_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('token_id')->constrained()->cascadeOnDelete();
            $table->string('field');
            $table->string('previous_value')->nullable();
            $table->string('new_value');
            $table->text('note')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['token_id', 'created_at']);
        });

        DB::table('tokens')->where('boesl_status', 'submitted')->update(['boesl_status' => 'sent']);
        DB::table('tokens')->where('boesl_status', 'not-required')->update(['boesl_status' => 'pending']);
        DB::table('tokens')->whereIn('file_status', ['active', 'on-hold'])->update(['file_status' => 'pending']);
        DB::table('tokens')->where('file_status', 'completed')->update(['file_status' => 'approved']);

        Schema::table('tokens', function (Blueprint $table) {
            $table->string('file_status')->default('pending')->change();
        });
    }

    public function down(): void
    {
        Schema::table('tokens', function (Blueprint $table) {
            $table->string('file_status')->default('active')->change();
        });

        DB::table('tokens')->where('boesl_status', 'sent')->update(['boesl_status' => 'submitted']);
        DB::table('tokens')->whereIn('file_status', ['pending', 'rejected', 'returned'])->update(['file_status' => 'active']);
        DB::table('tokens')->where('file_status', 'approved')->update(['file_status' => 'completed']);

        Schema::dropIfExists('token_status_histories');
    }
};
