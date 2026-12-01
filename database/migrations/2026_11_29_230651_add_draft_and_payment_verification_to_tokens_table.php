<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - is_draft: portal applications saved before submission. Every existing token stays submitted.
 * - submitted_at: when a portal draft was submitted (older tokens fall back to created_at).
 * - payment_*: the High Commission's payment check, kept apart from the online document review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tokens', function (Blueprint $table) {
            $table->boolean('is_draft')->default(false)->index();
            $table->timestamp('submitted_at')->nullable();
            $table->string('payment_status')->default('pending');
            $table->text('payment_remark')->nullable();
            $table->foreignId('payment_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('payment_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_verified_by');
            $table->dropIndex(['is_draft']);
            $table->dropColumn(['is_draft', 'submitted_at', 'payment_status', 'payment_remark', 'payment_verified_at']);
        });
    }
};
