<?php

namespace Tests\Feature;

use App\DocumentReviewStatus;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentRequirement;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\TokenActivityEvent;
use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PortalChecklistSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_token_form_offers_a_separate_pdf_field_for_each_visa_attestation_document(): void
    {
        [$portal, , , $category] = $this->visaAttestation();

        $response = $this->actingAs($portal)->get(route('portal.tokens.create'));

        $response->assertSee('data-checklist-category="'.$category->id.'"', false)
            ->assertSee('name="documents['.$this->requirement($category, 'Application letters')->id.']"', false)
            ->assertSee('name="documents['.$this->requirement($category, 'Visa and passport')->id.'][]"', false)
            ->assertSee('name="documents['.$this->requirement($category, 'LD and insurance')->id.'][]"', false)
            ->assertSee('data-required-above-workers="5"', false)
            ->assertSee('name="attested_source['.$this->requirement($category, 'Attested demand letter')->id.']"', false)
            ->assertSeeText('Number of workers')
            ->assertSeeText('Bank: Bank Islam Brunei Darussalam (BIBD)')
            ->assertSeeText("Account name: High Commission of The People's Republic of Bangladesh")
            ->assertSeeText('Account no.: 00-001-01-0072146')
            ->assertSee('name="demand_letter"', false)
            ->assertSee('value="draft" formnovalidate', false);
    }

    public function test_submission_stores_each_document_separately_and_opens_a_review_row_for_each_applicable_document(): void
    {
        Storage::fake('local');
        [$portal, $company, , $category] = $this->visaAttestation();

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), $this->payload($company, $category, 3));

        $token = Token::sole();
        $response->assertRedirect(route('portal.tokens.show', $token))
            ->assertSessionHas('success', 'Token submitted.')
            ->assertSessionHas('portal_submission_created', $token->id);
        $this->assertFalse($token->is_draft);
        $this->assertNotNull($token->submitted_at);
        $this->assertMatchesRegularExpression('/^VA-\d{8}$/', $token->token_number);
        $this->assertSame(3, $token->required_visa_attestation);
        $items = $token->checklistItems()->with('requirement', 'documents')->get()->keyBy('requirement.name');
        $this->assertSame(['Application letters', 'BOESL confirmation', 'Visa and passport', 'LD and insurance', 'Attested demand letter', 'Payment receipt'], $items->keys()->all());
        $this->assertSame(['application.pdf'], $items['Application letters']->documents->pluck('original_name')->all());
        $this->assertSame(['visa-1.pdf', 'visa-2.pdf'], $items['Visa and passport']->documents->pluck('original_name')->all());
        foreach ($items as $name => $item) {
            $this->assertSame(DocumentReviewStatus::Pending, $item->status, $name);
            $this->assertSame(in_array($name, ['Visa and passport', 'LD and insurance'], true) ? DocumentReviewStatus::Pending : null, $item->original_status, $name);
        }
        $this->assertSame(7, Document::where('type', Document::CHECKLIST_TYPE)->where('token_id', $token->id)->count());
        Storage::disk('local')->assertExists(Document::pluck('path')->all());
        $this->assertDatabaseHas('token_activities', ['token_id' => $token->id, 'event' => TokenActivityEvent::Submitted->value, 'actor_id' => $portal->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'portal-submit', 'record_id' => (string) $token->id, 'user_id' => $portal->id]);
        $this->assertSame(7, AuditLog::where('action', 'upload-document')->count());
    }

    public function test_submission_missing_required_documents_keeps_a_draft_with_the_uploaded_files(): void
    {
        Storage::fake('local');
        [$portal, $company, , $category] = $this->visaAttestation();
        $payload = $this->payload($company, $category, 3);
        $payload['documents'] = [$this->requirement($category, 'Application letters')->id => $this->pdf('application.pdf')];

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), $payload);

        $draft = Token::withDrafts()->sole();
        $response->assertRedirect(route('portal.tokens.edit', $draft))
            ->assertSessionHas('warning', 'Your draft was saved with the files you uploaded, but it cannot be submitted yet. Add the documents listed below, then submit.')
            ->assertSessionHasErrors([
                'documents.'.$this->requirement($category, 'BOESL confirmation')->id => 'Upload the BOESL confirmation document.',
                'documents.'.$this->requirement($category, 'Attested demand letter')->id => 'Choose an attested demand letter or upload a copy for Attested demand letter.',
            ]);
        $this->assertTrue($draft->is_draft);
        $this->assertSame(['application.pdf'], Document::pluck('original_name')->all());
        Storage::disk('local')->assertExists(Document::sole()->path);
        $this->assertDatabaseMissing('token_activities', ['event' => TokenActivityEvent::Submitted->value]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'save-draft', 'record_id' => (string) $draft->id]);
    }

    /** @return array<string, array{int, bool}> */
    public static function workerCounts(): array
    {
        return [
            'five workers do not need company-wide records' => [5, false],
            'six workers need company-wide records' => [6, true],
        ];
    }

    #[DataProvider('workerCounts')]
    public function test_company_wide_ld_and_wage_records_are_required_only_above_five_workers(int $workers, bool $needsCompanyRecords): void
    {
        Storage::fake('local');
        [$portal, $company, , $category] = $this->visaAttestation();

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), $this->payload($company, $category, $workers));

        $token = Token::withDrafts()->sole();
        $this->assertSame($needsCompanyRecords, $token->is_draft);
        $companyRecordErrors = [
            'documents.'.$this->requirement($category, 'Company-wide LD')->id => 'Upload the Company-wide LD document.',
            'documents.'.$this->requirement($category, 'Wage records')->id => 'Upload the Wage records document.',
        ];
        $needsCompanyRecords ? $response->assertSessionHasErrors($companyRecordErrors) : $response->assertSessionHasNoErrors();
    }

    public function test_company_wide_records_complete_an_application_above_five_workers(): void
    {
        Storage::fake('local');
        [$portal, $company, , $category] = $this->visaAttestation();
        $payload = $this->payload($company, $category, 12);
        $payload['documents'][$this->requirement($category, 'Company-wide LD')->id] = $this->pdf('all-ld.pdf', 25 * 1024);
        $payload['documents'][$this->requirement($category, 'Wage records')->id] = $this->pdf('wages.pdf');

        $this->actingAs($portal)->post(route('portal.tokens.store'), $payload)->assertSessionHasNoErrors();

        $token = Token::sole();
        $this->assertSame(8, $token->checklistItems()->count());
        $this->assertDatabaseHas('documents', ['token_id' => $token->id, 'original_name' => 'all-ld.pdf', 'size' => 25 * 1024 * 1024]);
    }

    #[TestWith(['Application letters', 'scan.png', 'image/png', 20, 'Application letters: upload PDF files only.'])]
    #[TestWith(['Application letters', 'letter.pdf', 'application/pdf', 10 * 1024 + 1, 'Application letters: each file may not be larger than 10 MB.'])]
    #[TestWith(['Company-wide LD', 'all-ld.pdf', 'application/pdf', 30 * 1024 + 1, 'Company-wide LD: each file may not be larger than 30 MB.'])]
    public function test_invalid_files_are_rejected_with_a_clear_message_and_nothing_is_saved(string $section, string $name, string $mime, int $kilobytes, string $message): void
    {
        Storage::fake('local');
        [$portal, $company, , $category] = $this->visaAttestation();
        $payload = $this->payload($company, $category, 12);
        $payload['documents'][$this->requirement($category, $section)->id] = UploadedFile::fake()->create($name, $kilobytes, $mime);

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), $payload);

        $response->assertSessionHasErrors(['documents.'.$this->requirement($category, $section)->id => $message]);
        $this->assertSame(0, Token::withDrafts()->count());
        $this->assertDatabaseCount('documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_file_in_a_multi_file_section_must_also_be_a_pdf(): void
    {
        Storage::fake('local');
        [$portal, $company, , $category] = $this->visaAttestation();
        $payload = $this->payload($company, $category, 3);
        $payload['documents'][$this->requirement($category, 'Visa and passport')->id][] = UploadedFile::fake()->create('worker-3.docx', 20, 'application/msword');

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), $payload);

        $response->assertSessionHasErrors(['documents.'.$this->requirement($category, 'Visa and passport')->id.'.2' => 'Visa and passport: upload PDF files only.']);
        $this->assertSame(0, Token::withDrafts()->count());
    }

    public function test_saving_a_draft_skips_the_required_checks_and_keeps_it_away_from_staff(): void
    {
        [$portal, $company, , $category] = $this->visaAttestation();
        $admin = $this->staff('administrator');

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'action' => 'draft',
        ]);

        $draft = Token::withDrafts()->sole();
        $response->assertRedirect(route('portal.tokens.edit', $draft))->assertSessionHas('success', 'Draft saved. You can finish and submit it later.');
        $this->assertTrue($draft->is_draft);
        $this->assertNull($draft->required_visa_attestation);
        $this->get(route('portal.tokens.index'))->assertSeeText('Draft application')->assertSee('href="'.route('portal.tokens.edit', $draft).'"', false);
        $this->get(route('portal.tokens.pdf', $draft))->assertNotFound();
        $this->actingAs($admin)->get(route('tokens.index'))->assertDontSeeText($draft->token_number);
        $this->get(route('tokens.show', $draft))->assertNotFound();
        $this->get(route('dashboard'))->assertViewHas('metrics', fn (array $metrics): bool => $metrics[1]['value'] === 0);
    }

    public function test_continuing_a_draft_shows_its_saved_files_with_remove_options_and_no_pdf(): void
    {
        Storage::fake('local');
        [$portal, $company, , $category] = $this->visaAttestation();
        $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'action' => 'draft',
            'documents' => [$this->requirement($category, 'Visa and passport')->id => [$this->pdf('visa-1.pdf')]],
        ]);
        $draft = Token::withDrafts()->sole();
        $visa = Document::sole();

        $this->get(route('portal.tokens.edit', $draft))
            ->assertSeeText('Continue draft application')
            ->assertSeeText('visa-1.pdf')
            ->assertSee('name="remove_documents[]" value="'.$visa->id.'"', false)
            ->assertSee('href="'.route('portal.tokens.documents.preview', [$draft, $visa]).'"', false)
            ->assertSee('value="submit"', false);
        $this->get(route('portal.tokens.show', $draft))
            ->assertSeeText('This application is a draft and has not been sent to the High Commission.')
            ->assertSeeText('Nothing uploaded yet.')
            ->assertDontSee('href="'.route('portal.tokens.pdf', $draft).'"', false)
            ->assertSee('href="'.route('portal.tokens.edit', $draft).'"', false);
    }

    public function test_dashboard_counts_drafts_and_the_list_can_show_only_drafts(): void
    {
        [$portal, $company, $agency, $category] = $this->visaAttestation();
        $draft = $this->draft($portal, $company, $agency, $category);
        $submitted = Token::create(['token_number' => 'VA-87654321', 'token_category_id' => $category->id, 'company_id' => $company->id, 'agency_id' => $agency->id,
            'received_on' => today(), 'required_visa_attestation' => 2, 'created_by' => $portal->id, 'submitted_via' => 'portal']);

        $this->actingAs($portal)->get(route('portal.dashboard'))
            ->assertViewHas('counts', fn (array $counts): bool => $counts['drafts'] === 1 && $counts['total'] === 1);
        $this->get(route('portal.tokens.index', ['drafts' => 1]))
            ->assertSee('href="'.route('portal.tokens.edit', $draft).'"', false)
            ->assertDontSeeText($submitted->token_number);
    }

    public function test_draft_policy_lets_only_the_owner_change_it_and_offers_no_pdf_or_resubmission(): void
    {
        [$portal, $company, $agency, $category] = $this->visaAttestation();
        $draft = $this->draft($portal, $company, $agency, $category);
        $otherAgencyUser = $this->portalUser('agency', Agency::create(['name' => 'Other Agency', 'is_active' => true]));

        $this->assertTrue(Gate::forUser($portal)->allows('update', $draft));
        $this->assertTrue(Gate::forUser($portal)->allows('uploadDocuments', $draft));
        $this->assertFalse(Gate::forUser($portal)->allows('downloadPdf', $draft));
        $this->assertFalse(Gate::forUser($portal)->allows('resubmit', $draft));
        $this->assertFalse(Gate::forUser($otherAgencyUser)->allows('update', $draft));
        $this->assertTrue(Gate::forUser($portal)->allows('downloadPdf', $draft->forceFill(['is_draft' => false])));
    }

    public function test_a_draft_can_be_finished_later_and_submitted_with_its_final_token_number(): void
    {
        Storage::fake('local');
        [$portal, $company, , $category] = $this->visaAttestation();
        $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'action' => 'draft',
            'documents' => [$this->requirement($category, 'Application letters')->id => $this->pdf('application.pdf')],
        ]);
        $draft = Token::withDrafts()->sole();
        $remaining = $this->payload($company, $category, 4);
        unset($remaining['documents'][$this->requirement($category, 'Application letters')->id], $remaining['company_id']);

        $response = $this->put(route('portal.tokens.update', $draft), $remaining + ['action' => 'submit']);

        $token = Token::sole();
        $response->assertRedirect(route('portal.tokens.show', $token))->assertSessionHas('portal_submission_created', $token->id);
        $this->assertFalse($token->is_draft);
        $this->assertMatchesRegularExpression('/^VA-\d{8}$/', $token->token_number);
        $this->assertSame(7, $token->documents()->where('type', Document::CHECKLIST_TYPE)->count());
        $this->assertSame(today()->toDateString(), $token->received_on->toDateString());
    }

    public function test_a_new_upload_replaces_a_single_file_document_and_files_can_be_removed_from_a_draft(): void
    {
        Storage::fake('local');
        [$portal, $company, , $category] = $this->visaAttestation();
        $letters = $this->requirement($category, 'Application letters');
        $visas = $this->requirement($category, 'Visa and passport');
        $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'action' => 'draft',
            'documents' => [$letters->id => $this->pdf('first-letter.pdf'), $visas->id => [$this->pdf('visa-1.pdf'), $this->pdf('visa-wrong.pdf')]],
        ]);
        $draft = Token::withDrafts()->sole();
        $first = Document::where('original_name', 'first-letter.pdf')->sole();
        $wrongVisa = Document::where('original_name', 'visa-wrong.pdf')->sole();

        $this->put(route('portal.tokens.update', $draft), [
            'token_category_id' => $category->id, 'action' => 'draft',
            'documents' => [$letters->id => $this->pdf('second-letter.pdf')],
            'remove_documents' => [$wrongVisa->id],
        ])->assertRedirect(route('portal.tokens.edit', $draft));

        $items = $draft->checklistItems()->with('requirement', 'documents')->get()->keyBy('requirement.name');
        $this->assertSame(['second-letter.pdf'], $items['Application letters']->documents->pluck('original_name')->all());
        $this->assertSame(['visa-1.pdf'], $items['Visa and passport']->documents->pluck('original_name')->all());
        $this->assertNotNull($first->fresh()->superseded_at);
        $this->assertNotNull($wrongVisa->fresh()->superseded_at);
        Storage::disk('local')->assertExists([$first->path, $wrongVisa->path]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'replace-document', 'module' => 'documents']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'remove-document', 'record_id' => (string) $wrongVisa->id]);
    }

    public function test_choosing_an_attested_demand_letter_from_the_portal_meets_the_section(): void
    {
        Storage::fake('local');
        [$portal, $company, $agency, $category] = $this->visaAttestation();
        $letter = $this->attestedDemandLetter($portal, $company, $agency);
        $attested = $this->requirement($category, 'Attested demand letter');
        $payload = $this->payload($company, $category, 3);
        unset($payload['documents'][$attested->id]);
        $payload['attested_source'][$attested->id] = 'portal';
        $payload['attested_documents'][$attested->id] = $letter->id;

        $this->actingAs($portal)->post(route('portal.tokens.store'), $payload)->assertSessionHasNoErrors();

        $item = Token::where('token_category_id', $category->id)->sole()->checklistItems()->where('document_requirement_id', $attested->id)->sole();
        $this->assertSame($letter->id, $item->attested_document_id);
        $this->assertSame(0, $item->documents()->count());
    }

    #[TestWith(['another company'])]
    #[TestWith(['not accepted'])]
    #[TestWith(['cancelled'])]
    public function test_only_accepted_demand_letters_of_the_same_company_can_be_chosen(string $problem): void
    {
        Storage::fake('local');
        [$portal, $company, $agency, $category] = $this->visaAttestation();
        $letter = $this->attestedDemandLetter($portal, $problem === 'another company' ? Company::create(['name' => 'Other Company', 'is_active' => true]) : $company, $agency, match ($problem) {
            'not accepted' => ['file_status' => 'pending', 'accepted_at' => null],
            'cancelled' => ['file_status' => 'cancelled', 'cancelled_at' => now()],
            default => [],
        });
        $attested = $this->requirement($category, 'Attested demand letter');
        $payload = $this->payload($company, $category, 3);
        unset($payload['documents'][$attested->id]);
        $payload['attested_documents'][$attested->id] = $letter->id;

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), $payload);

        $response->assertSessionHasErrors(['attested_documents.'.$attested->id => 'Attested demand letter: choose one of your attested demand letters for this company.']);
        $this->assertSame(0, Token::withDrafts()->where('token_category_id', $category->id)->count());
    }

    public function test_choosing_an_attested_letter_and_uploading_a_copy_together_is_rejected(): void
    {
        Storage::fake('local');
        [$portal, $company, $agency, $category] = $this->visaAttestation();
        $letter = $this->attestedDemandLetter($portal, $company, $agency);
        $attested = $this->requirement($category, 'Attested demand letter');
        $payload = $this->payload($company, $category, 3);
        $payload['attested_documents'][$attested->id] = $letter->id;

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), $payload);

        $response->assertSessionHasErrors(['attested_documents.'.$attested->id => 'Attested demand letter: choose an attested demand letter or upload a copy, not both.']);
    }

    /** @return array{User, Company, Agency, TokenCategory} */
    private function visaAttestation(): array
    {
        $company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $agency = Agency::create(['name' => 'Dhaka Agency', 'is_active' => true]);
        $category = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA', 'is_active' => true]);
        (new DocumentRequirementSeeder)->run();

        return [$this->portalUser('agency', $agency), $company, $agency, $category->load('documentRequirements')];
    }

    private function portalUser(string $role, Agency|Company $record): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->sole()->id, 'is_active' => true, $role.'_id' => $record->id]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true]);
    }

    private function requirement(TokenCategory $category, string $name): DocumentRequirement
    {
        return $category->documentRequirements->firstWhere('name', $name);
    }

    private function pdf(string $name, int $kilobytes = 20): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
    }

    /**
     * A complete Visa Attestation application for up to five workers.
     *
     * @return array<string, mixed>
     */
    private function payload(Company $company, TokenCategory $category, int $workers): array
    {
        $attested = $this->requirement($category, 'Attested demand letter');

        return [
            'company_id' => $company->id,
            'token_category_id' => $category->id,
            'required_visa_attestation' => $workers,
            'documents' => [
                $this->requirement($category, 'Application letters')->id => $this->pdf('application.pdf'),
                $this->requirement($category, 'BOESL confirmation')->id => $this->pdf('boesl-confirmation.pdf'),
                $this->requirement($category, 'Visa and passport')->id => [$this->pdf('visa-1.pdf'), $this->pdf('visa-2.pdf')],
                $this->requirement($category, 'LD and insurance')->id => [$this->pdf('ld-insurance.pdf')],
                $attested->id => $this->pdf('attested-demand-copy.pdf'),
                $this->requirement($category, 'Payment receipt')->id => $this->pdf('receipt.pdf'),
            ],
            'attested_source' => [$attested->id => 'upload'],
        ];
    }

    private function draft(User $portal, Company $company, Agency $agency, TokenCategory $category): Token
    {
        return Token::create([
            'token_number' => 'VA-'.fake()->unique()->numerify('########'), 'token_category_id' => $category->id,
            'company_id' => $company->id, 'agency_id' => $agency->id, 'received_on' => today(),
            'created_by' => $portal->id, 'submitted_via' => 'portal', 'is_draft' => true,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function attestedDemandLetter(User $portal, Company $company, Agency $agency, array $attributes = []): Document
    {
        $category = TokenCategory::firstOrCreate(['code' => 'DLS'], ['name' => 'Demand Letter Submission', 'is_active' => true]);
        $token = Token::create($attributes + [
            'token_number' => 'DLS-'.fake()->unique()->numerify('########'), 'token_category_id' => $category->id,
            'company_id' => $company->id, 'agency_id' => $agency->id, 'received_on' => today(), 'demanded_workers' => 10,
            'created_by' => $portal->id, 'submitted_via' => 'portal', 'file_status' => 'approved', 'accepted_at' => now(),
        ]);

        return Document::create([
            'token_id' => $token->id, 'type' => 'demand-letter', 'collection_key' => fake()->uuid(), 'version' => 1,
            'original_name' => 'attested-demand.pdf', 'path' => 'documents/tokens/'.$token->id.'/attested.pdf',
            'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $portal->id,
        ]);
    }
}
