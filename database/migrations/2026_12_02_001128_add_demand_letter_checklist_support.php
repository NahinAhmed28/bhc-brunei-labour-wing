<?php

use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Demand Letter Submission (DLS) checklist: checkpoints the High Commission ticks inside one upload
 * section, a copy of a section per recommended worker, sections an agency may explain instead of upload,
 * company documents reused from an earlier verified token, and the section that holds the demand letter.
 *
 * Existing installations already have the DLS category, so its checklist is added here through the
 * seeder that also serves fresh installs; it skips a category that already has a checklist. A category
 * that already has one (after a rollback, which keeps the sections tokens may use) gets the new switches
 * and checkpoints back on the sections named as in the seeded checklist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_checkpoints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_requirement_id')->constrained()->cascadeOnDelete();
            $table->string('checklist_reference', 20)->nullable();
            $table->string('label');
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();
            $table->index(['document_requirement_id', 'display_order'], 'doc_checkpoints_requirement_order_index');
        });

        Schema::create('token_checklist_checkpoints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('token_checklist_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_checkpoint_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('pending');
            $table->text('remark')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['token_checklist_item_id', 'document_checkpoint_id'], 'token_checkpoints_item_checkpoint_unique');
        });

        Schema::table('document_requirements', function (Blueprint $table) {
            $table->boolean('per_recommended_worker')->default(false)->after('is_sensitive');
            $table->boolean('allows_exception')->default(false)->after('per_recommended_worker');
            $table->boolean('reusable_for_company')->default(false)->after('allows_exception');
            $table->boolean('provides_demand_letter')->default(false)->after('reusable_for_company');
        });

        // The new unique index starts with token_id, so MySQL keeps an index for the token_id foreign key
        // while the old one is dropped.
        Schema::table('token_checklist_items', function (Blueprint $table) {
            $table->unsignedTinyInteger('recommended_worker')->default(0)->after('document_requirement_id');
            $table->text('exception_reason')->nullable()->after('remark');
            $table->unique(['token_id', 'document_requirement_id', 'recommended_worker'], 'token_checklist_items_token_requirement_worker_unique');
        });
        Schema::table('token_checklist_items', function (Blueprint $table) {
            $table->dropUnique(['token_id', 'document_requirement_id']);
        });

        Schema::table('tokens', function (Blueprint $table) {
            $table->unsignedTinyInteger('recommended_workers')->nullable()->after('pre_selected');
        });

        $seeder = new DocumentRequirementSeeder;
        $seeder->seedDemandLetterSubmission();
        $this->restoreDemandLetterSubmission($seeder);
    }

    public function down(): void
    {
        Schema::table('tokens', function (Blueprint $table) {
            $table->dropColumn('recommended_workers');
        });

        // Only one review row per token and document fits the old unique index.
        DB::table('token_checklist_items')->where('recommended_worker', '>', 0)->delete();
        Schema::table('token_checklist_items', function (Blueprint $table) {
            $table->unique(['token_id', 'document_requirement_id']);
        });
        Schema::table('token_checklist_items', function (Blueprint $table) {
            $table->dropUnique('token_checklist_items_token_requirement_worker_unique');
            $table->dropColumn(['recommended_worker', 'exception_reason']);
        });

        Schema::table('document_requirements', function (Blueprint $table) {
            $table->dropColumn(['per_recommended_worker', 'allows_exception', 'reusable_for_company', 'provides_demand_letter']);
        });

        Schema::dropIfExists('token_checklist_checkpoints');
        Schema::dropIfExists('document_checkpoints');
    }

    /**
     * Gives each section of an existing DLS checklist that is named as a seeded section (the first one
     * by checklist order) the seeded switches and, when it has none, the seeded checkpoints. The section
     * that holds the demand letter is also made required, because the demand letter is mandatory.
     */
    private function restoreDemandLetterSubmission(DocumentRequirementSeeder $seeder): void
    {
        $category = DB::table('token_categories')->whereRaw('UPPER(code) = ?', ['DLS'])->first();
        if ($category === null) {
            return;
        }

        $sections = DB::table('document_requirements')->where('token_category_id', $category->id)
            ->orderBy('display_order')->orderBy('id')->get()
            ->unique(fn (object $section): string => mb_strtolower($section->name))
            ->keyBy(fn (object $section): string => mb_strtolower($section->name));
        $now = now();

        foreach ((new ReflectionMethod($seeder, 'demandLetterSubmissionChecklist'))->invoke($seeder) as $seeded) {
            $section = $sections->get(mb_strtolower($seeded['name']));
            if ($section === null) {
                continue;
            }

            $flags = [];
            foreach (['per_recommended_worker', 'allows_exception', 'reusable_for_company', 'provides_demand_letter'] as $flag) {
                $flags[$flag] = (bool) ($seeded[$flag] ?? false);
            }
            if ($flags['provides_demand_letter']) {
                $flags += ['is_required' => true];
            }
            DB::table('document_requirements')->where('id', $section->id)->update($flags + ['updated_at' => $now]);

            if (DB::table('document_checkpoints')->where('document_requirement_id', $section->id)->exists()) {
                continue;
            }
            DB::table('document_checkpoints')->insert(array_map(fn (array $checkpoint, int $order): array => [
                'document_requirement_id' => $section->id,
                'checklist_reference' => $checkpoint[0],
                'label' => $checkpoint[1],
                'display_order' => $order + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ], $seeded['checkpoints'], array_keys($seeded['checkpoints'])));
        }
    }
};
