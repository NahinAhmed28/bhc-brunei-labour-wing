<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Worker module parity with Applicant Entry.
 *
 * - ic_received_date: Applicant Entry records when the IC card was received (ic_received_at);
 *   workers only had ic_status. Insurance already had insurance_date.
 * - documents.deleted_at: "Remove" on a worker document hides it but keeps the row and the
 *   stored file, so nothing uploaded is ever lost.
 *
 * Additive only: no existing column or row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->date('ic_received_date')->nullable()->after('ic_status');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });

        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn('ic_received_date');
        });
    }
};
