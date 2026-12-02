<?php

use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The configurable checklist of documents each token category requires.
 *
 * Existing installations already have the Visa Attestation (VA) category, so the 2026 revised BOESL
 * checklist is added here through the seeder that also serves fresh installs. The seeder skips a
 * category that already has a checklist, so neither path overwrites an administrator's changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('token_category_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('checklist_reference', 50)->nullable();
            $table->text('instructions')->nullable();
            $table->boolean('is_required')->default(true);
            $table->boolean('allows_multiple_files')->default(false);
            $table->unsignedSmallInteger('max_file_size_mb')->default(10);
            $table->unsignedInteger('required_above_workers')->nullable();
            $table->boolean('accepts_attested_demand_letter')->default(false);
            $table->boolean('requires_original_verification')->default(false);
            $table->boolean('is_sensitive')->default(false);
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['token_category_id', 'is_active', 'display_order'], 'doc_requirements_category_active_order_index');
        });

        (new DocumentRequirementSeeder)->seedVisaAttestation();
    }

    public function down(): void
    {
        Schema::dropIfExists('document_requirements');
    }
};
