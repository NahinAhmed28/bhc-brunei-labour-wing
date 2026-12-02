<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\DocumentCheckpoint;
use App\Models\DocumentRequirement;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use Database\Seeders\DocumentRequirementSeeder;
use Database\Seeders\TokenCategorySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentRequirementSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_visa_attestation_gets_the_2026_revised_boesl_checklist_once(): void
    {
        $category = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA']);

        $this->seed(DocumentRequirementSeeder::class);
        $this->seed(DocumentRequirementSeeder::class);

        $checklist = $category->documentRequirements()->get()->map(fn (DocumentRequirement $requirement): array => [
            $requirement->name, $requirement->checklist_reference, $requirement->allows_multiple_files, $requirement->max_file_size_mb,
            $requirement->required_above_workers, $requirement->accepts_attested_demand_letter, $requirement->requires_original_verification, $requirement->is_sensitive,
        ])->all();
        $this->assertSame([
            ['Application letters', '1', false, 10, null, false, false, false],
            ['BOESL confirmation', '2', false, 10, null, false, false, false],
            ['Visa and passport', '3, 8', true, 10, null, false, true, true],
            ['LD and insurance', '4, 5', true, 10, null, false, true, false],
            ['Attested demand letter', '6', false, 10, null, true, false, false],
            ['Payment receipt', '7', false, 10, null, false, false, false],
            ['Company-wide LD', '9', false, 30, 5, false, false, false],
            ['Wage records', '10', false, 30, 5, false, false, true],
        ], $checklist);
        $this->assertStringContainsString('Account no.: 00-001-01-0072146', DocumentRequirement::where('name', 'Payment receipt')->sole()->instructions);
    }

    public function test_demand_letter_submission_gets_its_checklist_with_the_lines_to_check_once(): void
    {
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS']);

        $this->seed(DocumentRequirementSeeder::class);
        $this->seed(DocumentRequirementSeeder::class);

        $requirements = $category->documentRequirements()->with('checkpoints')->get();
        $this->assertSame([
            ['Demand letters and authorization', '1–3', true, 10, false, false, false, false, true, ['1', '2', '3']],
            ['Employment contract', '4', true, 10, false, false, false, false, false, ['4']],
            ['Job Centre approval', '5', true, 10, false, false, false, false, false, ['5']],
            ['Company profile and registration', '6–9', true, 10, true, false, false, true, false, ['6', '7', '8', '9']],
            ['Existing workers and labour licence', '10, 17', true, 10, true, false, true, false, false, ['10', '17']],
            ['Company projects', '11', true, 30, false, false, true, false, false, ['11']],
            ['Business establishment', '12–13', true, 10, false, false, false, false, false, ['12', '13']],
            ['Staff accommodation', '14–15', true, 10, false, false, false, false, false, ['14', '15']],
            ['Salary and wage records', '18', true, 30, true, false, true, false, false, ['18']],
            ['Additional supporting documents', '16', true, 10, false, false, true, false, false, ['16']],
            ['Recommended worker', 'R1–R5', true, 10, true, true, false, false, false, ['R1', 'R2', 'R3', 'R4', 'R5']],
        ], $requirements->map(fn (DocumentRequirement $requirement): array => [
            $requirement->name, $requirement->checklist_reference, $requirement->is_required, $requirement->max_file_size_mb, $requirement->is_sensitive,
            $requirement->per_recommended_worker, $requirement->allows_exception, $requirement->reusable_for_company, $requirement->provides_demand_letter,
            $requirement->checkpoints->pluck('checklist_reference')->all(),
        ])->all());
        $this->assertFalse($requirements->contains(fn (DocumentRequirement $requirement): bool => $requirement->allows_multiple_files || $requirement->accepts_attested_demand_letter));
        $this->assertSame(23, DocumentCheckpoint::count());
        $this->assertSame('Authorization letter', $requirements->first()->checkpoints->last()->label);
        $letters = $requirements->sole(fn (DocumentRequirement $requirement): bool => $requirement->provides_demand_letter);
        $this->assertSame([true, false, true], [$letters->is_required, $letters->allows_exception, $letters->is_active]);
    }

    public function test_a_category_that_already_has_a_checklist_is_left_unchanged(): void
    {
        $category = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA']);
        DocumentRequirement::factory()->for($category, 'category')->create(['name' => 'Locally configured document']);

        $this->seed(DocumentRequirementSeeder::class);

        $this->assertSame(['Locally configured document'], $category->documentRequirements()->pluck('name')->all());
    }

    public function test_standard_checklists_are_seeded_once_for_every_category_except_visa_attestation(): void
    {
        $this->seed(TokenCategorySeeder::class);

        $this->seed(DocumentRequirementSeeder::class);
        $this->seed(DocumentRequirementSeeder::class);

        $categories = TokenCategory::with('documentRequirements.checkpoints')->get();
        $standardCategories = $categories->where('code', '!=', 'VA');
        $this->assertSame(['AC', 'AFN', 'AN', 'AP', 'CJC', 'DLS', 'O', 'RC', 'RM', 'RN', 'WR'], $standardCategories->pluck('code')->sort()->values()->all());
        foreach ($standardCategories as $category) {
            $requirements = $category->documentRequirements;
            $standardSections = $requirements->where('per_recommended_worker', false);
            $this->assertCount(10, $standardSections);
            $this->assertSame(10, $standardSections->where('is_required', true)->count());
            $this->assertSame(['Company projects', 'Salary and wage records'], $standardSections->where('max_file_size_mb', 30)->pluck('name')->values()->all());
            $this->assertSame(8, $standardSections->where('max_file_size_mb', 10)->count());
            $this->assertFalse($requirements->contains(fn (DocumentRequirement $requirement): bool => $requirement->allows_multiple_files));
            $this->assertSame(['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '17', '11', '12', '13', '14', '15', '18', '16'], $standardSections->flatMap->checkpoints->pluck('checklist_reference')->all());
            $this->assertSame(['R1', 'R2', 'R3', 'R4', 'R5'], $requirements->sole(fn (DocumentRequirement $requirement): bool => $requirement->per_recommended_worker)->checkpoints->pluck('checklist_reference')->all());
            $this->assertTrue($standardSections->firstWhere('name', 'Additional supporting documents')->allows_exception);
        }
        $this->assertSame(8, $categories->firstWhere('code', 'VA')->documentRequirements->count());
    }

    public function test_the_standard_checklist_migration_preserves_visa_attestation_and_configured_checklists(): void
    {
        $visa = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'va']);
        $demand = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS']);
        $replacement = TokenCategory::create(['name' => 'Worker Replacement', 'code' => 'WR']);
        $confirmation = TokenCategory::create(['name' => 'Request for Confirmation Letter', 'code' => 'RC']);
        (new DocumentRequirementSeeder)->seedVisaAttestation();
        (new DocumentRequirementSeeder)->seedDemandLetterSubmission();
        $demand->documentRequirements()->where('name', 'Additional supporting documents')->update(['is_required' => false, 'allows_exception' => false]);
        DocumentRequirement::factory()->for($replacement, 'category')->create(['name' => 'Locally configured document']);
        $existingVisaChecklist = $visa->documentRequirements()->with('checkpoints')->get()->toArray();
        $existingDemandChecklist = $demand->documentRequirements()->with('checkpoints')->get()->toArray();
        $migration = require database_path('migrations/2026_12_02_015039_seed_standard_checklists_for_non_visa_categories.php');

        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertSame($existingVisaChecklist, $visa->documentRequirements()->with('checkpoints')->get()->toArray());
        $this->assertSame($existingDemandChecklist, $demand->documentRequirements()->with('checkpoints')->get()->toArray());
        $this->assertSame(['Locally configured document'], $replacement->documentRequirements()->pluck('name')->all());
        $this->assertSame(11, $confirmation->documentRequirements()->count());
        $this->assertSame(23, DocumentCheckpoint::whereIn('document_requirement_id', $confirmation->documentRequirements()->select('id'))->count());
    }

    public function test_an_edited_demand_letter_checklist_is_left_unchanged_while_visa_attestation_is_seeded(): void
    {
        $demand = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS']);
        $visa = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA']);
        DocumentRequirement::factory()->for($demand, 'category')->create(['name' => 'Locally configured document']);

        $this->seed(DocumentRequirementSeeder::class);

        $this->assertSame(['Locally configured document'], $demand->documentRequirements()->pluck('name')->all());
        $this->assertSame(0, DocumentCheckpoint::count());
        $this->assertSame(8, $visa->documentRequirements()->count());
    }

    public function test_the_demand_letter_migration_adds_the_checklist_to_an_existing_demand_letter_category(): void
    {
        $migration = require database_path('migrations/2026_12_02_001128_add_demand_letter_checklist_support.php');
        $migration->down();
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS']);

        $migration->up();

        $this->assertSame(11, $category->documentRequirements()->count());
        $this->assertSame(23, DocumentCheckpoint::count());
    }

    public function test_rolling_back_and_rerunning_the_demand_letter_migration_restores_the_checklist_tokens_already_use(): void
    {
        $migration = require database_path('migrations/2026_12_02_001128_add_demand_letter_checklist_support.php');
        $migration->down();
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS']);
        $migration->up();
        $token = Token::create([
            'token_number' => 'DLS-00000001', 'token_category_id' => $category->id, 'received_on' => today(), 'created_by' => User::factory()->create()->id,
            'company_id' => Company::create(['name' => 'Harbour Company'])->id, 'agency_id' => Agency::create(['name' => 'Dhaka Agency'])->id,
        ]);
        $category->documentRequirements()->where('name', 'Employment contract')->sole()->checklistItems()->create(['token_id' => $token->id]);

        $migration->down();
        $migration->up();

        $requirements = $category->documentRequirements()->with('checkpoints')->get();
        $this->assertSame(11, $requirements->count());
        $this->assertSame(23, DocumentCheckpoint::count());
        $this->assertSame(['Recommended worker'], $requirements->where('per_recommended_worker', true)->pluck('name')->values()->all());
        $this->assertSame(['Demand letters and authorization'], $requirements->where('provides_demand_letter', true)->pluck('name')->values()->all());
        $this->assertSame(['Existing workers and labour licence', 'Company projects', 'Salary and wage records', 'Additional supporting documents'], $requirements->where('allows_exception', true)->pluck('name')->values()->all());
        $this->assertSame(['Company profile and registration'], $requirements->where('reusable_for_company', true)->pluck('name')->values()->all());
        $this->assertSame(['R1', 'R2', 'R3', 'R4', 'R5'], $requirements->firstWhere('name', 'Recommended worker')->checkpoints->pluck('checklist_reference')->all());
    }

    public function test_the_migration_adds_the_checklist_to_an_existing_visa_attestation_category(): void
    {
        $migrations = array_map(fn (string $file): Migration => require database_path('migrations/'.$file), [
            '2026_11_29_230649_create_document_requirements_table.php',
            '2026_11_29_230650_create_token_checklist_items_table.php',
            '2026_12_02_001128_add_demand_letter_checklist_support.php',
        ]);
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        $category = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA']);

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertSame(8, $category->documentRequirements()->count());
    }
}
