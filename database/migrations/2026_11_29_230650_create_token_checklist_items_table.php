<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per token and required document: the review of that document (online check and, where the
 * requirement asks for it, the physical original check). Uploaded files are documents rows linked to it;
 * a replaced or removed file gets superseded_at and stays downloadable for the audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('token_checklist_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('token_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_requirement_id')->constrained();
            $table->foreignId('attested_document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->string('status')->default('pending');
            $table->text('remark')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('original_status')->nullable();
            $table->text('original_remark')->nullable();
            $table->foreignId('original_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('original_verified_at')->nullable();
            $table->timestamps();
            $table->unique(['token_id', 'document_requirement_id']);
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('token_checklist_item_id')->nullable()->after('token_id')->constrained()->cascadeOnDelete();
            $table->timestamp('superseded_at')->nullable()->after('token_checklist_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('token_checklist_item_id');
            $table->dropColumn('superseded_at');
        });

        Schema::dropIfExists('token_checklist_items');
    }
};
