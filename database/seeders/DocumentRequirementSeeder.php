<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Gives the Visa Attestation (VA) category the BOESL Visa Attestation checklist (2026 revised).
 *
 * The create_document_requirements_table migration also runs this seeder, so it uses the query builder
 * and leaves a category alone once it has any checklist, keeping administrators' edits on reruns.
 */
class DocumentRequirementSeeder extends Seeder
{
    public const BANK_DETAILS = "Pay the fee to the High Commission's bank account, then upload the receipt.\n"
        ."Bank: Bank Islam Brunei Darussalam (BIBD)\n"
        ."Account name: High Commission of The People's Republic of Bangladesh\n"
        .'Account no.: 00-001-01-0072146';

    public function run(): void
    {
        $category = DB::table('token_categories')->whereRaw('UPPER(code) = ?', ['VA'])->first();
        if ($category === null || DB::table('document_requirements')->where('token_category_id', $category->id)->exists()) {
            return;
        }

        $now = now();
        $rows = [];
        foreach ($this->visaAttestationChecklist() as $index => $requirement) {
            $rows[] = $requirement + [
                'token_category_id' => $category->id,
                'instructions' => null,
                'is_required' => true,
                'allows_multiple_files' => false,
                'max_file_size_mb' => 10,
                'required_above_workers' => null,
                'accepts_attested_demand_letter' => false,
                'requires_original_verification' => false,
                'is_sensitive' => false,
                'display_order' => $index + 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('document_requirements')->insert($rows);
    }

    /**
     * Upload sections of the checklist; checklist_reference is the row number on the printed checklist.
     *
     * @return list<array<string, mixed>>
     */
    private function visaAttestationChecklist(): array
    {
        return [
            ['name' => 'Application letters', 'description' => 'Application letter for visa attestation on agency and company letterhead', 'checklist_reference' => '1'],
            ['name' => 'BOESL confirmation', 'description' => 'BOESL Confirmation Letter', 'checklist_reference' => '2'],
            ['name' => 'Visa and passport', 'description' => 'Visa scan and worker passport copy', 'checklist_reference' => '3, 8', 'allows_multiple_files' => true, 'requires_original_verification' => true, 'is_sensitive' => true],
            ['name' => 'LD and insurance', 'description' => 'LD and insurance scans', 'checklist_reference' => '4, 5', 'allows_multiple_files' => true, 'requires_original_verification' => true],
            ['name' => 'Attested demand letter', 'description' => 'Copy of the attested demand letter', 'checklist_reference' => '6', 'accepts_attested_demand_letter' => true],
            ['name' => 'Payment receipt', 'description' => 'Bank payment receipt slip or bank transfer printout', 'checklist_reference' => '7', 'instructions' => self::BANK_DETAILS],
            ['name' => 'Company-wide LD', 'description' => 'LD of all workers in the company', 'checklist_reference' => '9', 'max_file_size_mb' => 30, 'required_above_workers' => 5],
            ['name' => 'Wage records', 'description' => "Last three months' wage receipts for all Bangladeshi workers in the company", 'checklist_reference' => '10', 'max_file_size_mb' => 30, 'required_above_workers' => 5, 'is_sensitive' => true],
        ];
    }
}
