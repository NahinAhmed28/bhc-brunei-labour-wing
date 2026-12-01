<?php

namespace Tests\Feature;

use App\Models\DocumentRequirement;
use App\Models\TokenCategory;
use Database\Seeders\DocumentRequirementSeeder;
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

    public function test_a_category_that_already_has_a_checklist_is_left_unchanged(): void
    {
        $category = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA']);
        DocumentRequirement::factory()->for($category, 'category')->create(['name' => 'Locally configured document']);

        $this->seed(DocumentRequirementSeeder::class);

        $this->assertSame(['Locally configured document'], $category->documentRequirements()->pluck('name')->all());
    }

    public function test_the_migration_adds_the_checklist_to_an_existing_visa_attestation_category(): void
    {
        $migrations = array_map(fn (string $file): Migration => require database_path('migrations/'.$file), [
            '2026_11_29_230649_create_document_requirements_table.php',
            '2026_11_29_230650_create_token_checklist_items_table.php',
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
