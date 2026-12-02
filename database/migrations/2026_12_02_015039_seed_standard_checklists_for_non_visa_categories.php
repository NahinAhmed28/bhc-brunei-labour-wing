<?php

use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        (new DocumentRequirementSeeder)->seedStandardChecklists();
    }

    /** Preserve configured requirements and application history when rolling back. */
    public function down(): void {}
};
