<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class StandardDocumentChecklist
{
    public static function initialize(int $categoryId): void
    {
        $now = now();
        foreach (self::sections() as $index => $requirement) {
            $checkpoints = $requirement['checkpoints'];
            unset($requirement['checkpoints']);
            $requirementId = DB::table('document_requirements')->insertGetId($requirement + [
                'token_category_id' => $categoryId,
                'instructions' => null,
                'is_required' => true,
                'allows_multiple_files' => false,
                'max_file_size_mb' => 10,
                'required_above_workers' => null,
                'accepts_attested_demand_letter' => false,
                'requires_original_verification' => false,
                'is_sensitive' => false,
                'per_recommended_worker' => false,
                'allows_exception' => false,
                'reusable_for_company' => false,
                'provides_demand_letter' => false,
                'display_order' => $index + 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('document_checkpoints')->insert(array_map(fn (array $checkpoint, int $order): array => [
                'document_requirement_id' => $requirementId,
                'checklist_reference' => $checkpoint[0],
                'label' => $checkpoint[1],
                'display_order' => $order + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ], $checkpoints, array_keys($checkpoints)));
        }
    }

    /**
     * Upload sections of the Demand Letter Submission checklist, each with the printed checklist lines
     * ([checklist_reference, label]) the High Commission checks inside it. The recommended-worker section
     * is repeated for each recommended worker; R1-R5 are its lines.
     *
     * @return list<array<string, mixed>>
     */
    public static function sections(): array
    {
        return [
            ['name' => 'Demand letters and authorization', 'description' => 'Agency and company demand letters with contact details, and the authorization letter', 'checklist_reference' => '1–3', 'provides_demand_letter' => true, 'checkpoints' => [
                ['1', 'Agency demand letter (with contact number and email)'],
                ['2', 'Company demand letter (with contact number and email of the recruiting officer)'],
                ['3', 'Authorization letter'],
            ]],
            ['name' => 'Employment contract', 'description' => "Worker's contract with company seal and signature", 'checklist_reference' => '4', 'checkpoints' => [
                ['4', "Worker's contract (with company seal and signature)"],
            ]],
            ['name' => 'Job Centre approval', 'description' => 'Valid Job Centre approval', 'checklist_reference' => '5', 'checkpoints' => [
                ['5', 'Valid Job Centre approval'],
            ]],
            ['name' => 'Company profile and registration', 'description' => "Company profile, X Form or 16/17 licence, certificate of registration and owner's identity card", 'checklist_reference' => '6–9', 'reusable_for_company' => true, 'is_sensitive' => true, 'checkpoints' => [
                ['6', 'Company profile'],
                ['7', 'Company X Form or 16/17 licence'],
                ['8', 'Certificate of registration'],
                ['9', 'Identity card copy of owner(s)'],
            ]],
            ['name' => 'Existing workers and labour licence', 'description' => "Existing Bangladeshi workers' names, passport numbers and contacts, and the updated LD of all workers", 'checklist_reference' => '10, 17', 'allows_exception' => true, 'is_sensitive' => true, 'checkpoints' => [
                ['10', 'List of existing Bangladeshi workers (name, passport number and contact number)'],
                ['17', "Company's updated LD of all workers"],
            ]],
            ['name' => 'Company projects', 'description' => 'Completed and upcoming projects with pictures', 'checklist_reference' => '11', 'max_file_size_mb' => 30, 'allows_exception' => true, 'checkpoints' => [
                ['11', 'Projects completed and upcoming projects (with pictures)'],
            ]],
            ['name' => 'Business establishment', 'description' => 'Office agreement and pictures', 'checklist_reference' => '12–13', 'checkpoints' => [
                ['12', 'Business establishment / office agreement'],
                ['13', 'Pictures of business establishment / office'],
            ]],
            ['name' => 'Staff accommodation', 'description' => 'Staff house agreement and pictures', 'checklist_reference' => '14–15', 'checkpoints' => [
                ['14', 'Staff house agreement'],
                ['15', 'Staff house pictures'],
            ]],
            ['name' => 'Salary and wage records', 'description' => 'Wage receipts of all Bangladeshi workers for the past three months', 'checklist_reference' => '18', 'max_file_size_mb' => 30, 'allows_exception' => true, 'is_sensitive' => true, 'checkpoints' => [
                ['18', 'Wage receipts of all Bangladeshi workers for the past three months'],
            ]],
            ['name' => 'Additional supporting documents', 'description' => "Employment agency licence, builder's licence, certificates and other relevant documents", 'checklist_reference' => '16', 'allows_exception' => true, 'checkpoints' => [
                ['16', "Additional documents (such as employment agency licence, builder's licence, certificates)"],
            ]],
            ['name' => 'Recommended worker', 'description' => 'Recommendation letters, pre-selection declaration, passport and previous Employment Pass for one recommended worker', 'checklist_reference' => 'R1–R5', 'per_recommended_worker' => true, 'is_sensitive' => true, 'checkpoints' => [
                ['R1', "Agency recommendation on letterhead with the worker's Bangladesh contact number"],
                ['R2', "Company recommendation on letterhead with the worker's Bangladesh contact number"],
                ['R3', 'Declaration for recommendation (pre-selection) of aspirant migrant workers'],
                ['R4', "Worker's passport copy"],
                ['R5', 'Previous Employment Pass (if previously employed in Brunei)'],
            ]],
        ];
    }
}
