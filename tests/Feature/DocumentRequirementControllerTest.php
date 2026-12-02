<?php

namespace Tests\Feature;

use App\DocumentReviewStatus;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\DocumentCheckpoint;
use App\Models\DocumentRequirement;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\TokenChecklistItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DocumentRequirementControllerTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['super-admin'])]
    #[TestWith(['administrator'])]
    public function test_administrators_add_a_required_document_that_the_portal_form_then_asks_for(string $role): void
    {
        $category = TokenCategory::create(['name' => 'Agency Change', 'code' => 'AC', 'is_active' => true]);

        $response = $this->actingAs($this->staff($role))->post(route('token-categories.document-requirements.store', $category), $this->requirementData([
            'name' => 'Release letter', 'description' => 'Release letter from the previous agency', 'checklist_reference' => '1',
        ]));

        $requirement = DocumentRequirement::sole();
        $response->assertRedirect(route('token-categories.edit', $category).'#required-documents');
        $this->assertSame([$category->id, 'Release letter', true, false, 10], [$requirement->token_category_id, $requirement->name, $requirement->is_required, $requirement->allows_multiple_files, $requirement->max_file_size_mb]);
        $this->assertDatabaseHas('audit_logs', ['module' => 'document-requirements', 'action' => 'create', 'record_id' => (string) $requirement->id]);
        $this->get(route('token-categories.edit', $category))->assertSeeText('Release letter from the previous agency');
        $this->actingAs($this->portalUser())->get(route('portal.tokens.create'))
            ->assertSee('name="documents['.$requirement->id.']"', false)
            ->assertSeeText('Release letter');
    }

    public function test_a_worker_threshold_needs_a_category_that_has_a_number_of_workers(): void
    {
        $others = TokenCategory::create(['name' => 'Others', 'code' => 'O', 'is_active' => true]);
        $visa = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA', 'is_active' => true]);
        $this->actingAs($this->staff('administrator'));

        $this->post(route('token-categories.document-requirements.store', $others), $this->requirementData(['required_above_workers' => 5]))
            ->assertSessionHasErrors(['required_above_workers' => 'This category has no number of workers, so a worker threshold cannot apply to it.']);
        $this->post(route('token-categories.document-requirements.store', $visa), $this->requirementData(['required_above_workers' => 5]))
            ->assertSessionHasNoErrors();

        $this->assertSame(5, DocumentRequirement::sole()->required_above_workers);
    }

    public function test_the_file_size_limit_cannot_exceed_the_maximum(): void
    {
        $category = TokenCategory::create(['name' => 'Others', 'code' => 'O', 'is_active' => true]);

        $this->actingAs($this->staff('administrator'))
            ->post(route('token-categories.document-requirements.store', $category), $this->requirementData(['max_file_size_mb' => DocumentRequirement::MAX_FILE_SIZE_LIMIT_MB + 1]))
            ->assertSessionHasErrors(['max_file_size_mb' => 'The maximum file size field must not be greater than 50.']);

        $this->assertDatabaseCount('document_requirements', 0);
    }

    public function test_editing_a_required_document_updates_every_rule(): void
    {
        $requirement = DocumentRequirement::factory()->create();

        $this->actingAs($this->staff('administrator'))->put(route('token-categories.document-requirements.update', [$requirement->category, $requirement]), [
            'name' => 'Worker passports', 'max_file_size_mb' => 30, 'allows_multiple_files' => '1', 'is_sensitive' => '1',
            'is_required' => '0', 'is_active' => '1',
        ])->assertRedirect(route('token-categories.edit', $requirement->category).'#required-documents');

        $requirement->refresh();
        $this->assertSame(['Worker passports', 30, true, true, false], [$requirement->name, $requirement->max_file_size_mb, $requirement->allows_multiple_files, $requirement->is_sensitive, $requirement->is_required]);
    }

    public function test_the_document_form_disables_the_worker_threshold_for_categories_without_workers(): void
    {
        $others = TokenCategory::create(['name' => 'Others', 'code' => 'O', 'is_active' => true]);
        $requirement = DocumentRequirement::factory()->for(TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA']), 'category')->create(['name' => 'Wage records']);
        $this->actingAs($this->staff('administrator'));

        $this->get(route('token-categories.document-requirements.create', $others))
            ->assertSeeText('This category has no number of workers.')
            ->assertSee('action="'.route('token-categories.document-requirements.store', $others).'"', false);
        $this->get(route('token-categories.document-requirements.edit', [$requirement->category, $requirement]))
            ->assertSee('value="Wage records"', false)
            ->assertDontSeeText('This category has no number of workers.');
    }

    public function test_a_document_of_another_category_is_not_found(): void
    {
        $requirement = DocumentRequirement::factory()->create();
        $otherCategory = TokenCategory::create(['name' => 'Others', 'code' => 'O']);

        $this->actingAs($this->staff('super-admin'))
            ->get(route('token-categories.document-requirements.edit', [$otherCategory, $requirement]))
            ->assertNotFound();
    }

    public function test_only_super_administrators_remove_documents_and_used_ones_are_deactivated(): void
    {
        $unused = DocumentRequirement::factory()->create();
        $used = DocumentRequirement::factory()->for($unused->category, 'category')->create();
        $used->checklistItems()->create(['token_id' => $this->token($used->category)->id]);

        $this->actingAs($this->staff('administrator'))->delete(route('token-categories.document-requirements.destroy', [$unused->category, $unused]))->assertForbidden();
        $this->actingAs($this->staff('super-admin'));
        $this->delete(route('token-categories.document-requirements.destroy', [$unused->category, $unused]))->assertSessionHas('success', 'Required document removed.');
        $this->delete(route('token-categories.document-requirements.destroy', [$used->category, $used]))->assertSessionHas('success', 'Required document deactivated. Tokens that already use it keep their files.');

        $this->assertModelMissing($unused);
        $this->assertFalse($used->fresh()->is_active);
    }

    public function test_checkpoint_lines_create_update_and_delete_the_sections_checkpoints(): void
    {
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        $this->actingAs($this->staff('administrator'));

        $this->post(route('token-categories.document-requirements.store', $category), $this->requirementData([
            'checkpoints' => "1 | Agency demand letter\n\n2 | Company demand letter",
        ]))->assertSessionHasNoErrors();

        $requirement = DocumentRequirement::sole();
        $this->assertSame([['1', 'Agency demand letter', 1], ['2', 'Company demand letter', 2]], $this->checkpointRows($requirement));
        $agencyLetter = $requirement->checkpoints()->where('label', 'Agency demand letter')->sole();
        $companyLetter = $requirement->checkpoints()->where('label', 'Company demand letter')->sole();
        $review = $this->checkedItem($requirement, 'pending')->checkpointReviews()->create(['document_checkpoint_id' => $agencyLetter->id, 'status' => 'verified']);

        $this->put(route('token-categories.document-requirements.update', [$category, $requirement]), $this->requirementData([
            'checkpoints' => "A | Company demand letter\nAgency demand letter\n3 | Authorization letter",
        ]))->assertSessionHasNoErrors();

        $this->assertSame([['A', 'Company demand letter', 1], [null, 'Agency demand letter', 2], ['3', 'Authorization letter', 3]], $this->checkpointRows($requirement));
        $this->assertSame([$companyLetter->id, $agencyLetter->id], $requirement->checkpoints()->limit(2)->pluck('id')->all());
        $this->assertModelExists($review);
        $audit = AuditLog::where('module', 'document-requirements')->where('action', 'update')->sole();
        $this->assertSame(['1 | Agency demand letter', '2 | Company demand letter'], $audit->old_values['checkpoints']);
        $this->assertSame(['A | Company demand letter', 'Agency demand letter', '3 | Authorization letter'], $audit->new_values['checkpoints']);
        $this->get(route('token-categories.document-requirements.edit', [$category, $requirement]))
            ->assertSee("A | Company demand letter\nAgency demand letter\n3 | Authorization letter", false);

        $this->put(route('token-categories.document-requirements.update', [$category, $requirement]), $this->requirementData([
            'checkpoints' => '3 | Authorization letter',
        ]))->assertSessionHasNoErrors();

        $this->assertSame([['3', 'Authorization letter', 1]], $this->checkpointRows($requirement));
        $this->assertModelMissing($review);
    }

    public function test_changing_the_checkpoints_resets_the_section_status_of_undecided_applications_only(): void
    {
        $requirement = DocumentRequirement::factory()->create();
        $undecided = $this->checkedItem($requirement, 'verified');
        $approved = $this->checkedItem($requirement, 'verified', ['file_status' => 'approved', 'accepted_at' => now()]);

        $this->actingAs($this->staff('administrator'))->put(route('token-categories.document-requirements.update', [$requirement->category, $requirement]), $this->requirementData([
            'checkpoints' => 'Signed contract',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(DocumentReviewStatus::Pending, $undecided->fresh()->status);
        $this->assertSame(DocumentReviewStatus::Verified, $approved->fresh()->status);
    }

    /** @return array<string, array{array<string, string>, string, string}> */
    public static function invalidCheckpointLines(): array
    {
        return [
            'no label' => [['checkpoints' => '1 |'], 'checkpoints', 'Checkpoint line 1 needs a label after the |.'],
            'long reference' => [['checkpoints' => "Letter\n".str_repeat('R', 21).' | Licence'], 'checkpoints', 'Checkpoint line 2: the checklist reference can have at most 20 characters.'],
            'repeated label' => [['checkpoints' => "1 | Licence\n2 | licence"], 'checkpoints', 'Checkpoint line 2 repeats the label "licence". Each checkpoint needs a different label.'],
            'attested and reusable' => [['accepts_attested_demand_letter' => '1', 'reusable_for_company' => '1'], 'reusable_for_company', 'A document cannot both accept an attested demand letter and reuse a verified company document. Choose one.'],
            'optional demand letter' => [['provides_demand_letter' => '1', 'is_required' => '0'], 'is_required', 'The document that holds the demand letter is mandatory. Keep it required.'],
            'explained demand letter' => [['provides_demand_letter' => '1', 'allows_exception' => '1'], 'allows_exception', 'The demand letter is mandatory, so the agency cannot explain it instead of uploading it. Turn off the explanation.'],
        ];
    }

    /** @param array<string, string> $input */
    #[DataProvider('invalidCheckpointLines')]
    public function test_invalid_checkpoint_lines_and_conflicting_switches_are_refused(array $input, string $field, string $message): void
    {
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);

        $this->actingAs($this->staff('administrator'))->post(route('token-categories.document-requirements.store', $category), $this->requirementData($input))
            ->assertSessionHasErrors([$field => $message]);

        $this->assertDatabaseCount('document_requirements', 0);
    }

    public function test_only_one_active_document_of_a_category_holds_the_demand_letter(): void
    {
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        $letters = DocumentRequirement::factory()->for($category, 'category')->create(['name' => 'Demand letters', 'provides_demand_letter' => true]);
        $this->actingAs($this->staff('administrator'));

        $this->post(route('token-categories.document-requirements.store', $category), $this->requirementData(['provides_demand_letter' => '1']))
            ->assertSessionHasErrors(['provides_demand_letter' => 'The Demand letters document already holds the demand letter for this category. Only one active document can.']);
        $this->post(route('token-categories.document-requirements.store', $category), $this->requirementData(['provides_demand_letter' => '1', 'is_active' => '0']))
            ->assertSessionHasNoErrors();
        $this->put(route('token-categories.document-requirements.update', [$category, $letters]), $this->requirementData(['name' => 'Demand letters', 'provides_demand_letter' => '1']))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, DocumentRequirement::where('provides_demand_letter', true)->count());
    }

    public function test_only_demand_letter_submission_documents_can_repeat_per_recommended_worker(): void
    {
        $others = TokenCategory::create(['name' => 'Others', 'code' => 'O', 'is_active' => true]);
        $demand = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        $this->actingAs($this->staff('administrator'));

        $this->post(route('token-categories.document-requirements.store', $others), $this->requirementData(['per_recommended_worker' => '1']))
            ->assertSessionHasErrors(['per_recommended_worker' => 'Only the Demand Letter Submission category has recommended workers.']);
        $this->post(route('token-categories.document-requirements.store', $demand), $this->requirementData([
            'per_recommended_worker' => '1', 'allows_exception' => '1', 'reusable_for_company' => '1',
        ]))->assertSessionHasNoErrors();

        $requirement = DocumentRequirement::sole();
        $this->assertSame([true, true, true, false], [$requirement->per_recommended_worker, $requirement->allows_exception, $requirement->reusable_for_company, $requirement->provides_demand_letter]);
    }

    public function test_a_section_tokens_already_use_cannot_switch_between_one_copy_and_one_per_recommended_worker(): void
    {
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        $used = DocumentRequirement::factory()->for($category, 'category')->create(['name' => 'Recommended worker', 'per_recommended_worker' => true]);
        $this->checkedItem($used, 'pending');
        $unused = DocumentRequirement::factory()->for($category, 'category')->create(['name' => 'Worker passport']);
        $this->actingAs($this->staff('administrator'));

        $this->put(route('token-categories.document-requirements.update', [$category, $used]), $this->requirementData(['name' => 'Recommended worker']))
            ->assertSessionHasErrors(['per_recommended_worker' => 'Create a new section instead: tokens already use this section.']);
        $this->put(route('token-categories.document-requirements.update', [$category, $used]), $this->requirementData(['name' => 'Recommended workers', 'per_recommended_worker' => '1']))
            ->assertSessionHasNoErrors();
        $this->put(route('token-categories.document-requirements.update', [$category, $unused]), $this->requirementData(['name' => 'Worker passport', 'per_recommended_worker' => '1']))
            ->assertSessionHasNoErrors();

        $this->assertSame(['Recommended workers', true], [$used->fresh()->name, $used->fresh()->per_recommended_worker]);
        $this->assertTrue($unused->fresh()->per_recommended_worker);
    }

    public function test_the_category_page_lists_the_new_switches_and_the_checkpoint_count(): void
    {
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        $requirement = DocumentRequirement::factory()->for($category, 'category')->create([
            'per_recommended_worker' => true, 'allows_exception' => true, 'reusable_for_company' => true, 'provides_demand_letter' => true,
        ]);
        DocumentCheckpoint::factory()->count(3)->for($requirement, 'requirement')->create();

        $this->actingAs($this->staff('administrator'))->get(route('token-categories.edit', $category))
            ->assertSeeText('One copy per recommended worker')
            ->assertSeeText('Agency may explain instead of uploading')
            ->assertSeeText('Verified company document can be reused')
            ->assertSeeText('Holds the demand letter')
            ->assertSeeText('3 checkpoints checked separately');
    }

    #[TestWith(['data-entry'])]
    #[TestWith(['viewer'])]
    public function test_other_staff_roles_cannot_configure_checklists(string $role): void
    {
        $category = TokenCategory::create(['name' => 'Others', 'code' => 'O']);

        $this->actingAs($this->staff($role))->post(route('token-categories.document-requirements.store', $category), $this->requirementData())->assertForbidden();

        $this->assertDatabaseCount('document_requirements', 0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function requirementData(array $overrides = []): array
    {
        return $overrides + ['name' => 'Supporting letter', 'max_file_size_mb' => 10, 'is_required' => '1', 'allows_multiple_files' => '0', 'is_active' => '1'];
    }

    /**
     * The section's checkpoints in order, as [reference, label, display order].
     *
     * @return list<array{?string, string, int}>
     */
    private function checkpointRows(DocumentRequirement $requirement): array
    {
        return $requirement->checkpoints()->get()->map(fn (DocumentCheckpoint $checkpoint): array => [$checkpoint->checklist_reference, $checkpoint->label, $checkpoint->display_order])->all();
    }

    /** @param array<string, mixed> $tokenAttributes */
    private function checkedItem(DocumentRequirement $requirement, string $status, array $tokenAttributes = []): TokenChecklistItem
    {
        return $requirement->checklistItems()->create(['token_id' => $this->token($requirement->category, $tokenAttributes)->id, 'status' => $status]);
    }

    /** @param array<string, mixed> $attributes */
    private function token(TokenCategory $category, array $attributes = []): Token
    {
        return Token::create($attributes + [
            'token_number' => 'C-'.fake()->unique()->numerify('########'), 'token_category_id' => $category->id, 'received_on' => today(),
            'company_id' => Company::firstOrCreate(['name' => 'Harbour Company'])->id, 'agency_id' => Agency::firstOrCreate(['name' => 'Dhaka Agency'])->id,
            'created_by' => User::factory()->create()->id,
        ]);
    }

    private function portalUser(): User
    {
        return User::factory()->create(['role_id' => Role::where('name', 'agency')->sole()->id, 'is_active' => true, 'agency_id' => Agency::create(['name' => 'Portal Agency', 'is_active' => true])->id]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true]);
    }
}
