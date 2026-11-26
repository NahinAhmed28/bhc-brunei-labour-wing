<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('agency_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('company_id')->nullable()->unique()->constrained()->nullOnDelete();
        });

        foreach (['agency' => 'Agency', 'company' => 'Company'] as $name => $label) {
            DB::table('roles')->insertOrIgnore([
                'name' => $name,
                'label' => $label,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $roleIds = DB::table('roles')->whereIn('name', ['agency', 'company'])->pluck('id');
        DB::table('users')->whereIn('role_id', $roleIds)->update(['role_id' => null, 'is_active' => false]);

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['agency_id']);
            $table->dropUnique(['company_id']);
            $table->dropConstrainedForeignId('agency_id');
            $table->dropConstrainedForeignId('company_id');
        });

        DB::table('roles')->whereIn('id', $roleIds)->delete();
    }
};
