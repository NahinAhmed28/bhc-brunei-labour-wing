<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\DocumentRequirement;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function token(TokenCategory $category): Token
    {
        return Token::create([
            'token_number' => 'C-12345678', 'token_category_id' => $category->id, 'received_on' => today(),
            'company_id' => Company::create(['name' => 'Harbour Company'])->id, 'agency_id' => Agency::create(['name' => 'Dhaka Agency'])->id,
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
