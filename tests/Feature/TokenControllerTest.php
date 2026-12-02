<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\TokenTransferHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TokenControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_open_the_token_create_page(): void
    {
        $role = Role::create(['name' => 'administrator', 'label' => 'Administrator']);
        $administrator = User::factory()->create(['role_id' => $role->id]);

        $response = $this->actingAs($administrator)->get(route('tokens.create'));

        $response->assertOk();
        $response->assertSeeText('Create Token');
        $response->assertSee('action="'.route('tokens.store').'"', false);
        $response->assertSee('value="'.e($administrator->name).'" disabled', false);
        $response->assertSeeText('The file is initially assigned to the user creating it.');
        $response->assertDontSee('name="current_holder_id"', false);
    }

    public function test_new_token_is_initially_assigned_to_the_user_who_created_it(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $differentHolder = User::factory()->create(['is_active' => true]);

        $response = $this->actingAs($administrator)->post(route('tokens.store'), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'current_holder_id' => $differentHolder->id,
            'received_by' => 'Spoofed Officer',
        ]);

        $token = Token::query()->sole();

        $response->assertRedirect(route('tokens.edit', $token));
        $this->assertSame($administrator->id, $token->created_by);
        $this->assertSame($administrator->id, $token->current_holder_id);
        $this->assertSame($administrator->name, $token->received_by);
        $this->assertMatchesRegularExpression('/^DLS-\d{8}$/', $token->token_number);
        $this->assertDatabaseHas('token_transfer_histories', [
            'token_id' => $token->id,
            'previous_holder_id' => null,
            'new_holder_id' => $administrator->id,
            'transferred_by' => $administrator->id,
            'remarks' => 'Initial file assignment',
        ]);
    }

    public function test_reference_number_can_be_reused_for_multiple_tokens(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $tokenData = [
            'token_number' => 'SHARED-REFERENCE-100',
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
        ];

        $this->actingAs($administrator)->post(route('tokens.store'), $tokenData)->assertRedirect();
        $this->actingAs($administrator)->post(route('tokens.store'), $tokenData)->assertRedirect();

        $this->assertSame(2, Token::where('token_number', 'SHARED-REFERENCE-100')->count());
    }

    public function test_create_does_not_persist_change_reason_as_a_token_attribute(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();

        $response = $this->actingAs($administrator)->post(route('tokens.store'), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'change_reason' => 'Initial submission note',
        ]);

        $token = Token::sole();

        $response->assertRedirect(route('tokens.edit', $token));
        $this->assertDatabaseHas('tokens', [
            'id' => $token->id,
            'demanded_workers' => 60,
        ]);
    }

    public function test_demand_letter_submission_requires_demanded_workers(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();

        $response = $this->actingAs($administrator)->post(route('tokens.store'), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
        ]);

        $response->assertSessionHasErrors('demanded_workers');
        $this->assertDatabaseCount('tokens', 0);
    }

    public function test_non_demand_letter_category_discards_worker_demand_options(): void
    {
        [$administrator, $company, $agency] = $this->createTokenDependencies();
        $category = TokenCategory::create(['name' => 'Other Submission', 'code' => 'OTHER']);

        $response = $this->actingAs($administrator)->post(route('tokens.store'), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'pre_selected' => true,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
        ]);

        $token = Token::sole();

        $response->assertRedirect(route('tokens.edit', $token));
        $this->assertNull($token->demanded_workers);
        $this->assertFalse($token->pre_selected);
    }

    public function test_change_pre_worker_category_requires_the_number_of_workers_to_change(): void
    {
        [$administrator, $company, $agency] = $this->createTokenDependencies();
        $category = TokenCategory::create(['name' => 'Change Pre Worker', 'code' => 'CPA']);

        $response = $this->actingAs($administrator)->post(route('tokens.store'), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
        ]);

        $response->assertSessionHasErrors('required_worker_changes');
        $this->assertDatabaseCount('tokens', 0);
    }

    public function test_change_pre_worker_category_stores_only_its_required_worker_count(): void
    {
        [$administrator, $company, $agency] = $this->createTokenDependencies();
        $category = TokenCategory::create(['name' => 'Change Pre Worker', 'code' => 'CPA']);

        $response = $this->actingAs($administrator)->post(route('tokens.store'), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 99,
            'required_visa_attestation' => 88,
            'required_worker_changes' => 7,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
        ]);

        $token = Token::sole();

        $response->assertRedirect(route('tokens.edit', $token));
        $this->assertSame(7, $token->required_worker_changes);
        $this->assertNull($token->demanded_workers);
        $this->assertNull($token->required_visa_attestation);
    }

    public function test_create_form_marks_category_specific_fields_for_dynamic_display(): void
    {
        [$administrator] = $this->createTokenDependencies();
        TokenCategory::create(['name' => 'Change Pre Worker', 'code' => 'CPA', 'display_order' => 2]);

        $response = $this->actingAs($administrator)->get(route('tokens.create'));

        $response->assertSee('data-category-code="DLS"', false);
        $response->assertSee('data-category-code="CPA"', false);
        $response->assertSee('id="demandedWorkersGroup"', false);
        $response->assertSee('id="preSelectedGroup"', false);
        $response->assertSee('id="workerChangesGroup"', false);
        $response->assertSee('name="required_worker_changes"', false);
        $response->assertSee("var isDLS = code === 'DLS';", false);
        $response->assertSee("var isCPA = code === 'CPA';", false);
    }

    public function test_update_stores_change_reason_only_in_the_audit_log(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $token = Token::create([
            'token_number' => 'BHC-2608-00001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'received_by' => 'Legacy Officer',
            'created_by' => $administrator->id,
            'updated_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->put(route('tokens.update', $token), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'sent',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'remarks' => 'Legacy record updated.',
            'received_by' => 'Replacement Officer',
            'change_reason' => 'BOESL submission completed',
        ]);

        $response->assertRedirect(route('tokens.edit', $token));
        $this->assertDatabaseHas('tokens', [
            'id' => $token->id,
            'boesl_status' => 'sent',
            'remarks' => 'Legacy record updated.',
            'received_by' => 'Legacy Officer',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'tokens',
            'record_id' => (string) $token->id,
            'reason' => 'BOESL submission completed',
        ]);
    }

    public function test_super_admin_can_change_a_tokens_company_and_agency(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $newCompany = Company::create(['name' => 'Riverside Industries']);
        $newAgency = Agency::create(['name' => 'Global Staffing Agency']);
        $token = Token::create([
            'token_number' => 'BHC-2608-00001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'created_by' => $administrator->id,
            'updated_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->put(route('tokens.update', $token), [
            'company_id' => $newCompany->id,
            'agency_id' => $newAgency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'change_reason' => 'Correcting company and agency',
        ]);

        $response->assertRedirect(route('tokens.edit', $token));
        $this->assertDatabaseHas('tokens', [
            'id' => $token->id,
            'company_id' => $newCompany->id,
            'agency_id' => $newAgency->id,
        ]);
    }

    public function test_administrator_cannot_change_a_tokens_company_or_agency(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies('administrator');
        $newCompany = Company::create(['name' => 'Riverside Industries']);
        $newAgency = Agency::create(['name' => 'Global Staffing Agency']);
        $token = Token::create([
            'token_number' => 'BHC-2608-00001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'created_by' => $administrator->id,
            'updated_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->put(route('tokens.update', $token), [
            'company_id' => $newCompany->id,
            'agency_id' => $newAgency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
        ]);

        $response->assertRedirect(route('tokens.edit', $token));
        $this->assertDatabaseHas('tokens', [
            'id' => $token->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
        ]);
    }

    public function test_received_by_is_disabled_on_the_edit_form(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $token = Token::create([
            'token_number' => 'BHC-2608-00001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'received_by' => 'Legacy Officer',
            'created_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->get(route('tokens.edit', $token));

        $response->assertSee('value="Legacy Officer" disabled', false);
        $response->assertDontSee('name="received_by"', false);
        $response->assertSeeText('This imported record value cannot be changed.');
    }

    public function test_edit_transfers_the_file_between_users_and_returns_to_the_edit_page(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $previousHolder = User::factory()->create(['role_id' => $administrator->role_id, 'name' => 'Previous Officer', 'is_active' => true]);
        $newHolder = User::factory()->create(['role_id' => $administrator->role_id, 'name' => 'New Officer', 'is_active' => true]);
        $token = Token::create([
            'token_number' => 'BHC-2608-00001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'current_holder_id' => $previousHolder->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'created_by' => $administrator->id,
            'updated_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->put(route('tokens.update', $token), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'current_holder_id' => $newHolder->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'change_reason' => 'Transferred for review',
        ]);

        $response->assertRedirect(route('tokens.edit', $token));
        $this->assertDatabaseHas('tokens', ['id' => $token->id, 'current_holder_id' => $newHolder->id]);
        $this->assertDatabaseHas('token_transfer_histories', [
            'token_id' => $token->id,
            'previous_holder_id' => $previousHolder->id,
            'new_holder_id' => $newHolder->id,
            'transferred_by' => $administrator->id,
            'remarks' => 'Transferred for review',
        ]);
    }

    public function test_edit_form_uses_active_users_and_omits_amount_and_receipt_fields(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $holder = User::factory()->create(['role_id' => $administrator->role_id, 'name' => 'File Review Officer', 'is_active' => true]);
        User::factory()->create(['role_id' => $administrator->role_id, 'name' => 'Inactive Review Officer', 'is_active' => false]);
        $token = Token::create([
            'token_number' => 'BHC-2608-00001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'created_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->get(route('tokens.edit', $token));

        $response->assertSee('name="current_holder_id"', false);
        $response->assertSeeText('File Review Officer');
        $response->assertDontSeeText('Inactive Review Officer');
        $response->assertDontSee('name="current_desk_id"', false);
        $response->assertDontSee('name="amount"', false);
        $response->assertDontSee('name="receipt_number"', false);
    }

    public function test_token_cannot_be_transferred_to_an_inactive_user(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $inactiveHolder = User::factory()->create([
            'role_id' => $administrator->role_id,
            'is_active' => false,
        ]);
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update(['current_holder_id' => $administrator->id]);

        $response = $this->actingAs($administrator)->put(route('tokens.update', $token), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'current_holder_id' => $inactiveHolder->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
        ]);

        $response->assertSessionHasErrors('current_holder_id');
        $this->assertSame($administrator->id, $token->fresh()->current_holder_id);
    }

    public function test_token_details_offer_view_and_download_pdf_actions(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update(['submitted_via' => 'portal']);

        $response = $this->actingAs($administrator)->get(route('tokens.show', $token));

        $response->assertSee(
            'href="'.route('tokens.pdf', $token).'" target="_blank" rel="noopener"',
            false,
        );
        $response->assertSeeText('View PDF');
        $response->assertSee(
            'href="'.route('tokens.pdf', [$token, 'download' => 1]).'"',
            false,
        );
        $response->assertSeeText('Download PDF');
    }

    public function test_token_edit_page_opens_the_pdf_in_a_new_tab_and_offers_its_download(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $token = $this->createToken($administrator, $company, $agency, $category);

        $response = $this->actingAs($administrator)->get(route('tokens.edit', $token));

        $response->assertSee(
            'href="'.route('tokens.pdf', $token).'" target="_blank" rel="noopener"',
            false,
        );
        $response->assertSeeText('View Token PDF');
        $response->assertSee('href="'.route('tokens.pdf', [$token, 'download' => 1]).'"', false);
        $response->assertSeeText('Download PDF');
    }

    public function test_token_pdf_is_displayed_inline_instead_of_downloaded(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $token = $this->createToken($administrator, $company, $agency, $category);

        $response = $this->actingAs($administrator)->get(route('tokens.pdf', $token));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('inline', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString($token->token_number.'.pdf', (string) $response->headers->get('content-disposition'));
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'tokens',
            'record_id' => (string) $token->id,
            'action' => 'view-pdf',
        ]);
    }

    public function test_token_pdf_can_be_downloaded_after_creation(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $token = $this->createToken($administrator, $company, $agency, $category);

        $response = $this->actingAs($administrator)->get(route('tokens.pdf', [
            'token' => $token,
            'download' => 1,
        ]));

        $response->assertOk();
        $response->assertDownload($token->token_number.'.pdf');
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'tokens',
            'record_id' => (string) $token->id,
            'action' => 'download-pdf',
        ]);
    }

    public function test_token_pdf_loads_when_the_reference_contains_filename_unsafe_characters(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update(['token_number' => 'REF/2026:001']);

        $response = $this->actingAs($administrator)->get(route('tokens.pdf', $token));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('inline', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString('REF-2026-001.pdf', (string) $response->headers->get('content-disposition'));
    }

    public function test_token_pdf_displays_the_token_category(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $token = $this->createToken($administrator, $company, $agency, $category);

        $pdfHtml = view('pdf.token', [
            'token' => $token->load(['company', 'agency', 'category', 'currentHolder']),
        ])->render();

        $this->assertStringContainsString('Token category', $pdfHtml);
        $this->assertStringContainsString('Demand Letter Submission', $pdfHtml);
    }

    public function test_token_pdf_displays_creator_dates_and_notes_without_bhc_or_approved_worker_details(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $administrator->update(['name' => 'Token Creation Officer']);
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update([
            'bhc_number' => 'BHC-PRIVATE-100',
            'approved_workers' => 27,
            'received_on' => '2026-08-29',
            'remarks' => 'Bring the original supporting documents.',
            'created_at' => '2026-08-30 14:25:00',
        ]);

        $pdfHtml = view('pdf.token', [
            'token' => $token->fresh()->load(['company', 'agency', 'category', 'creator.role']),
        ])->render();

        $this->assertStringContainsString('Received date', $pdfHtml);
        $this->assertStringContainsString('29 August 2026', $pdfHtml);
        $this->assertStringContainsString('Token generated date', $pdfHtml);
        $this->assertStringContainsString('30 August 2026, 14:25', $pdfHtml);
        $this->assertStringContainsString('Token created by', $pdfHtml);
        $this->assertStringContainsString('Token Creation Officer', $pdfHtml);
        $this->assertStringContainsString('Notes', $pdfHtml);
        $this->assertStringContainsString('Bring the original supporting documents.', $pdfHtml);
        $this->assertStringNotContainsString('Approved workers', $pdfHtml);
        $this->assertStringNotContainsString('BHC number', $pdfHtml);
        $this->assertStringNotContainsString('BHC-PRIVATE-100', $pdfHtml);
        $this->assertStringNotContainsString('File holder', $pdfHtml);
    }

    public function test_token_list_displays_the_filtered_result_count(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $matchingToken = $this->createToken($administrator, $company, $agency, $category);
        $matchingToken->update(['token_number' => 'DLS-11111111']);
        $otherToken = $this->createToken($administrator, $company, $agency, $category);
        $otherToken->update(['token_number' => 'DLS-22222222']);

        $response = $this->actingAs($administrator)->get(route('tokens.index', ['q' => '11111111']));

        $response->assertSeeText('1 matching tokens');
        $response->assertSeeText('1 token record found for the current filters.');
        $response->assertSeeText('DLS-11111111');
        $response->assertDontSeeText('DLS-22222222');
    }

    public function test_token_list_loads_background_filter_controls(): void
    {
        [$administrator] = $this->createTokenDependencies();

        $response = $this->actingAs($administrator)->get(route('tokens.index'));

        $response->assertSee('id="token-filter-form"', false);
        $response->assertSee('id="token-search" name="q" type="search"', false);
        $response->assertSee('id="token-results"', false);
        $response->assertSee('id="token-filter-error"', false);
        $response->assertSee('src="'.asset('assets/js/token-filters.js').'"', false);
    }

    public function test_background_filtering_returns_only_matching_results_counts_and_pagination(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        for ($index = 0; $index < 16; $index++) {
            $token = $this->createToken($administrator, $company, $agency, $category);
            $token->update(['token_number' => 'MATCH-'.$index, 'received_on' => '2026-09-03']);
        }
        $otherToken = $this->createToken($administrator, $company, $agency, $category);
        $otherToken->update(['token_number' => 'EXCLUDED-TOKEN']);

        $response = $this->actingAs($administrator)->getJson(route('tokens.index', [
            'q' => 'MATCH', 'from_date' => '2026-09-03', 'to_date' => '2026-09-03', 'page' => 2,
        ]));

        $response->assertOk()->assertJsonPath('matching_count', '16');
        $html = $response->json('html');
        $this->assertStringContainsString('MATCH-', $html);
        $this->assertStringNotContainsString('EXCLUDED-TOKEN', $html);
        $this->assertStringContainsString('token-table-view', $html);
        $this->assertStringContainsString('token-card-view', $html);
        $this->assertStringContainsString('data-token-modal-url=', $html);
        $this->assertStringContainsString('list-pagination', $html);
        $this->assertStringContainsString('q=MATCH', $html);
        $this->assertStringContainsString('from_date=2026-09-03', $html);
        $this->assertStringNotContainsString('token-filter-form', $html);
        $this->assertStringNotContainsString('<html', $html);
    }

    public function test_background_filtering_returns_an_empty_list_when_nothing_matches(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $this->createToken($administrator, $company, $agency, $category);

        $response = $this->actingAs($administrator)->getJson(route('tokens.index', ['q' => 'NO-MATCH']));

        $response->assertOk()->assertJsonPath('matching_count', '0');
        $this->assertStringContainsString('No token submissions match these filters.', $response->json('html'));
        $this->assertStringNotContainsString('list-pagination', $response->json('html'));
    }

    public function test_background_filtering_returns_validation_errors_without_redirecting(): void
    {
        [$administrator] = $this->createTokenDependencies();

        $response = $this->actingAs($administrator)->getJson(route('tokens.index', [
            'from_date' => '2026-09-04', 'to_date' => '2026-09-02',
        ]));

        $response->assertUnprocessable()->assertJsonValidationErrors('to_date');
    }

    public function test_background_filtering_requires_authentication(): void
    {
        $this->getJson(route('tokens.index'))->assertUnauthorized();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_token_list_filters_by_creator_independently_of_assignee(bool $isActive): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $creator = User::factory()->create(['name' => 'Creator <Officer>', 'is_active' => $isActive]);
        $matchingToken = $this->createToken($creator, $company, $agency, $category);
        $matchingToken->update(['current_holder_id' => $administrator->id]);
        $otherToken = $this->createToken($administrator, $company, $agency, $category);
        $otherToken->update(['current_holder_id' => $creator->id]);

        $response = $this->actingAs($administrator)->get(route('tokens.index', ['created_by' => $creator->id]));

        $this->assertSame([$matchingToken->id], $response->viewData('tokens')->getCollection()->modelKeys());
        $response->assertSee('for="creator-filter">Created by</label>', false);
        $response->assertSee('value="'.$creator->id.'" selected>Creator &lt;Officer&gt;</option>', false);
        $response->assertSee('for="holder-filter">Assigned to</label>', false);
    }

    public function test_assigned_to_filter_uses_latest_transfer_and_supports_legacy_assignments(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $holder = User::factory()->create(['name' => 'Assigned Officer', 'is_active' => false]);
        $legacyToken = $this->createToken($administrator, $company, $agency, $category);
        $legacyToken->update(['current_holder_id' => $holder->id]);
        $transferredToken = $this->createToken($administrator, $company, $agency, $category);
        $transferredToken->update(['current_holder_id' => $administrator->id]);
        TokenTransferHistory::create([
            'token_id' => $transferredToken->id,
            'new_holder_id' => $holder->id,
            'transferred_by' => $administrator->id,
            'transferred_at' => '2026-09-02 12:00:00',
        ]);
        $noLongerAssigned = $this->createToken($holder, $company, $agency, $category);
        $noLongerAssigned->update(['current_holder_id' => $holder->id]);
        foreach ([$holder->id, $administrator->id] as $index => $holderId) {
            TokenTransferHistory::create([
                'token_id' => $noLongerAssigned->id,
                'new_holder_id' => $holderId,
                'transferred_by' => $administrator->id,
                'transferred_at' => '2026-09-0'.($index + 1).' 12:00:00',
            ]);
        }
        $this->createToken($administrator, $company, $agency, $category);

        $response = $this->actingAs($administrator)->get(route('tokens.index', ['holder_id' => $holder->id]));

        $this->assertSame([$legacyToken->id, $transferredToken->id], $response->viewData('tokens')->getCollection()->sortBy('id')->modelKeys());
        $response->assertSee('value="'.$holder->id.'" selected>Assigned Officer</option>', false);
    }

    /**
     * @param  array<string, string>  $filters
     * @param  list<string>  $expectedDates
     */
    #[TestWith([['from_date' => '2026-09-02', 'to_date' => '2026-09-04'], ['2026-09-04', '2026-09-03', '2026-09-02']])]
    #[TestWith([['from_date' => '2026-09-04'], ['2026-09-05', '2026-09-04']])]
    #[TestWith([['to_date' => '2026-09-02'], ['2026-09-02', '2026-09-01']])]
    #[TestWith([['from_date' => '2026-09-03', 'to_date' => '2026-09-03'], ['2026-09-03']])]
    #[TestWith([['from_date' => '2026-09-06'], []])]
    #[TestWith([['from_date' => '', 'to_date' => '', 'bhc_number' => ''], ['2026-09-05', '2026-09-04', '2026-09-03', '2026-09-02', '2026-09-01']])]
    public function test_token_list_filters_by_inclusive_received_dates(array $filters, array $expectedDates): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        foreach (['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04', '2026-09-05'] as $receivedDate) {
            $token = $this->createToken($administrator, $company, $agency, $category);
            $token->update(['received_on' => $receivedDate, 'created_at' => '2026-09-10 12:00:00']);
        }

        $response = $this->actingAs($administrator)->get(route('tokens.index', $filters));

        $response->assertOk();
        $this->assertSame($expectedDates, $response->viewData('tokens')->getCollection()
            ->map(fn (Token $token): string => $token->received_on->format('Y-m-d'))->all());
    }

    #[TestWith(['BHC-001/2026', '001/2026'])]
    #[TestWith(['BHC-001/2026', 'BHC-001/2026'])]
    #[TestWith(['0', '0'])]
    #[TestWith(["' OR 1=1 --", "' OR 1=1 --"])]
    #[TestWith(['<script>alert(1)</script>', '<script>alert(1)</script>'])]
    public function test_bhc_text_filter_searches_only_bhc_numbers(string $bhcNumber, string $search): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $matchingToken = $this->createToken($administrator, $company, $agency, $category);
        $matchingToken->update(['bhc_number' => $bhcNumber]);
        $otherToken = $this->createToken($administrator, $company, $agency, $category);
        $otherToken->update(['token_number' => $search, 'bhc_number' => 'BHC-999/1999']);

        $response = $this->actingAs($administrator)->get(route('tokens.index', ['bhc_number' => $search]));

        $this->assertSame([$matchingToken->id], $response->viewData('tokens')->getCollection()->modelKeys());
        $response->assertSee('name="bhc_number" type="text"', false);
        $response->assertSee('value="'.e($search).'"', false);
        $response->assertDontSee('name="bhc_status"', false);
    }

    public function test_user_bhc_and_date_filters_combine_and_persist_in_pagination(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $creator = User::factory()->create();
        for ($index = 0; $index < 16; $index++) {
            $token = $this->createToken($creator, $company, $agency, $category);
            $token->update(['bhc_number' => 'BHC-001/2026', 'received_on' => '2026-09-03', 'current_holder_id' => $administrator->id]);
        }
        $outsideDateRange = $this->createToken($creator, $company, $agency, $category);
        $outsideDateRange->update(['bhc_number' => 'BHC-001/2026', 'received_on' => '2026-09-01', 'current_holder_id' => $administrator->id]);
        $differentBhc = $this->createToken($creator, $company, $agency, $category);
        $differentBhc->update(['bhc_number' => 'BHC-999/2026', 'received_on' => '2026-09-03', 'current_holder_id' => $administrator->id]);
        $differentCreator = $this->createToken($administrator, $company, $agency, $category);
        $differentCreator->update(['bhc_number' => 'BHC-001/2026', 'received_on' => '2026-09-03', 'current_holder_id' => $administrator->id]);
        $differentHolder = $this->createToken($creator, $company, $agency, $category);
        $differentHolder->update(['bhc_number' => 'BHC-001/2026', 'received_on' => '2026-09-03', 'current_holder_id' => $creator->id]);
        $filters = ['bhc_number' => '001/2026', 'from_date' => '2026-09-02', 'to_date' => '2026-09-04', 'created_by' => (string) $creator->id, 'holder_id' => (string) $administrator->id];

        $response = $this->actingAs($administrator)->get(route('tokens.index', $filters));

        $this->assertSame(16, $response->viewData('tokens')->total());
        parse_str(parse_url($response->viewData('tokens')->nextPageUrl(), PHP_URL_QUERY), $nextPageFilters);
        $this->assertSame($filters + ['page' => '2'], $nextPageFilters);
        $response->assertSee('name="from_date" type="date"', false);
        $response->assertSee('name="to_date" type="date"', false);
        $response->assertSee('value="2026-09-02"', false);
        $response->assertSee('value="2026-09-04"', false);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    #[TestWith([['from_date' => 'not-a-date'], 'from_date'])]
    #[TestWith([['to_date' => '2026-02-30'], 'to_date'])]
    #[TestWith([['from_date' => '2026-09-04', 'to_date' => '2026-09-02'], 'to_date'])]
    #[TestWith([['bhc_number' => ['001/2026']], 'bhc_number'])]
    #[TestWith([['created_by' => 'not-a-user'], 'created_by'])]
    #[TestWith([['created_by' => 999999], 'created_by'])]
    #[TestWith([['created_by' => [1]], 'created_by'])]
    #[TestWith([['holder_id' => 'not-a-user'], 'holder_id'])]
    #[TestWith([['holder_id' => 999999], 'holder_id'])]
    #[TestWith([['holder_id' => [1]], 'holder_id'])]
    public function test_token_list_rejects_invalid_filters(array $filters, string $invalidField): void
    {
        [$administrator] = $this->createTokenDependencies();

        $response = $this->actingAs($administrator)->from(route('tokens.index'))
            ->get(route('tokens.index', $filters));

        $response->assertRedirect(route('tokens.index'));
        $response->assertSessionHasErrors($invalidField);
    }

    public function test_edit_form_displays_saved_site_visit_information(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies('administrator');
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update([
            'site_visit_required' => true,
            'site_visit_date' => '2026-09-05',
            'site_visit_by' => 'Officer <Amin>',
        ]);

        $response = $this->actingAs($administrator)->get(route('tokens.edit', $token));

        $response->assertSeeText('Site Visit Information');
        $response->assertSee('name="site_visit_required"', false);
        $response->assertSee('value="1" selected>Yes', false);
        $response->assertSee('name="site_visit_date"', false);
        $response->assertSee('value="2026-09-05"', false);
        $response->assertSee('name="site_visit_by"', false);
        $response->assertSee('value="Officer &lt;Amin&gt;"', false);
    }

    #[TestWith([1, '2026-09-05', 'Visiting Officer'])]
    #[TestWith([0, null, null])]
    public function test_administrator_can_update_or_clear_site_visit_information(int $required, ?string $visitDate, ?string $visitedBy): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies('administrator');
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update([
            'site_visit_required' => ! $required,
            'site_visit_date' => '2026-09-01',
            'site_visit_by' => 'Previous Officer',
        ]);

        $response = $this->actingAs($administrator)->put(route('tokens.update', $token), [
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'token_category_id' => $category->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'boesl_status' => 'pending',
            'site_visit_required' => $required,
            'site_visit_date' => $visitDate,
            'site_visit_by' => $visitedBy,
        ]);

        $response->assertRedirect(route('tokens.edit', $token));
        $response->assertSessionHasNoErrors();
        $token->refresh();
        $this->assertSame((bool) $required, $token->site_visit_required);
        $this->assertSame($visitDate, $token->site_visit_date?->format('Y-m-d'));
        $this->assertSame($visitedBy, $token->site_visit_by);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'tokens',
            'record_id' => (string) $token->id,
            'action' => 'update',
        ]);
    }

    public function test_invalid_site_visit_information_is_rejected_without_changing_the_token(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies('administrator');
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update(['site_visit_required' => true, 'site_visit_date' => '2026-09-01', 'site_visit_by' => 'Original Officer']);

        $response = $this->actingAs($administrator)->from(route('tokens.edit', $token))
            ->put(route('tokens.update', $token), [
                'company_id' => $company->id,
                'agency_id' => $agency->id,
                'token_category_id' => $category->id,
                'received_on' => '2026-08-30',
                'demanded_workers' => 60,
                'boesl_status' => 'pending',
                'site_visit_required' => 'invalid',
                'site_visit_date' => 'not-a-date',
                'site_visit_by' => str_repeat('x', 256),
            ]);

        $response->assertRedirect(route('tokens.edit', $token));
        $response->assertSessionHasErrors(['site_visit_required', 'site_visit_date', 'site_visit_by']);
        $token->refresh();
        $this->assertTrue($token->site_visit_required);
        $this->assertSame('2026-09-01', $token->site_visit_date->format('Y-m-d'));
        $this->assertSame('Original Officer', $token->site_visit_by);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_site_visit_form_retains_submitted_values_after_validation_errors(): void
    {
        [$administrator, $company, $agency, $category] = $this->createTokenDependencies();
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update(['site_visit_required' => true, 'site_visit_date' => '2026-09-01', 'site_visit_by' => 'Original Officer']);

        $response = $this->actingAs($administrator)->withSession(['_old_input' => [
            'site_visit_required' => '0',
            'site_visit_date' => '2026-09-06',
            'site_visit_by' => 'Replacement Officer',
        ]])->get(route('tokens.edit', $token));

        $response->assertSee('value="0" selected>No', false);
        $response->assertSee('value="2026-09-06"', false);
        $response->assertSee('value="Replacement Officer"', false);
    }

    public function test_token_pdf_displays_the_required_visa_attestation_count(): void
    {
        [$administrator, $company, $agency] = $this->createTokenDependencies();
        $category = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA']);
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update([
            'demanded_workers' => null,
            'required_visa_attestation' => 24,
        ]);

        $pdfHtml = view('pdf.token', [
            'token' => $token->load(['company', 'agency', 'category', 'currentHolder']),
        ])->render();

        $this->assertStringContainsString('Required visa attestations', $pdfHtml);
        $this->assertStringContainsString('>24<', $pdfHtml);
        $this->assertStringNotContainsString('Demanded workers', $pdfHtml);
    }

    public function test_token_pdf_displays_the_change_pre_worker_count_in_a_details_box(): void
    {
        [$administrator, $company, $agency] = $this->createTokenDependencies();
        $category = TokenCategory::create(['name' => 'Change Pre Worker', 'code' => 'CPA']);
        $token = $this->createToken($administrator, $company, $agency, $category);
        $token->update([
            'demanded_workers' => null,
            'required_worker_changes' => 7,
        ]);

        $pdfHtml = view('pdf.token', [
            'token' => $token->load(['company', 'agency', 'category', 'currentHolder']),
        ])->render();

        $this->assertStringContainsString('Workers requiring change', $pdfHtml);
        $this->assertStringContainsString('>7<', $pdfHtml);
        $this->assertStringContainsString('class="details-box"', $pdfHtml);
        $this->assertStringContainsString('.top h1 { font-family: DejaVu Serif, serif; margin: 0; font-size: 26px; }', $pdfHtml);
        $this->assertStringContainsString('.token { font-size: 18px;', $pdfHtml);
    }

    /**
     * @return array{User, Company, Agency, TokenCategory}
     */
    private function createTokenDependencies(string $roleName = 'super-admin'): array
    {
        $role = Role::create(['name' => $roleName, 'label' => ucwords(str_replace('-', ' ', $roleName))]);
        $administrator = User::factory()->create(['role_id' => $role->id]);
        $company = Company::create(['name' => 'Brunei Harbour Services']);
        $agency = Agency::create(['name' => 'Dhaka Workforce Agency']);
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS']);

        return [$administrator, $company, $agency, $category];
    }

    private function createToken(User $user, Company $company, Agency $agency, TokenCategory $category): Token
    {
        return Token::create([
            'token_number' => 'BHC-2608-00001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 60,
            'approved_workers' => 40,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
    }
}
