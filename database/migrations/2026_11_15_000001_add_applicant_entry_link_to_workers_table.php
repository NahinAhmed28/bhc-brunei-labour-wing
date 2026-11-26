<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Applicant Entry becomes the source of worker data.
 *
 * - applicant_entry_id ties each worker to exactly one Applicant Entry applicant (upsert key).
 * - source_* keep the raw reference values sent by Applicant Entry, so a worker that could not
 *   be linked to a token automatically can still be identified and linked later.
 * - token_id becomes nullable: many applicants carry a BHC reference that matches no token.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->setTokenNullable(true);

        Schema::table('workers', function (Blueprint $table) {
            $table->unsignedBigInteger('applicant_entry_id')->nullable()->unique()->after('id');
            $table->string('source_bhc_no')->nullable()->after('remarks');
            $table->string('source_company_name')->nullable()->after('source_bhc_no');
            $table->string('source_agency_name')->nullable()->after('source_company_name');
            $table->timestamp('applicant_entry_synced_at')->nullable()->after('source_agency_name');
        });
    }

    public function down(): void
    {
        if (DB::table('workers')->whereNull('token_id')->exists()) {
            throw new RuntimeException('Cannot roll back: some workers have no token. Link them to a token, or restore the pre-sync database backup.');
        }

        Schema::table('workers', function (Blueprint $table) {
            $table->dropUnique(['applicant_entry_id']);
            $table->dropColumn(['applicant_entry_id', 'source_bhc_no', 'source_company_name', 'source_agency_name', 'applicant_entry_synced_at']);
        });

        $this->setTokenNullable(false);
    }

    private function setTokenNullable(bool $nullable): void
    {
        // MySQL/MariaDB: the constraint still carries its pre-rename name and must be dropped to alter the column.
        // SQLite rebuilds the table on change() and keeps the foreign key.
        $isMysql = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

        if ($isMysql) {
            Schema::table('workers', fn (Blueprint $table) => $table->dropForeign('applicants_token_id_foreign'));
        }

        Schema::table('workers', function (Blueprint $table) use ($nullable, $isMysql) {
            $table->unsignedBigInteger('token_id')->nullable($nullable)->change();
            if ($isMysql) {
                $table->foreign('token_id', 'applicants_token_id_foreign')->references('id')->on('tokens');
            }
        });
    }
};
