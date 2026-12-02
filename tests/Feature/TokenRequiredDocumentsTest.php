<?php

namespace Tests\Feature;

use App\DocumentReviewStatus;
use App\Models\Agency;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentRequirement;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\TokenChecklistItem;
use App\Models\User;
use App\TokenActivityEvent;
use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TokenRequiredDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private TokenCategory $visaAttestation;

    private TokenCategory $demandLetterSubmission;

    private Company $company;

    private Agency $agency;

    private User $agencyUser;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->visaAttestation = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA', 'is_active' => true]);
        $this->demandLetterSubmission = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        (new DocumentRequirementSeeder)->seedVisaAttestation();
        (new DocumentRequirementSeeder)->seedDemandLetterSubmission();
        $this->company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $this->agency = Agency::create(['name' => 'Dhaka Agency', 'is_active' => true]);
        $this->agencyUser = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'agency'], ['label' => 'Agency'])->id, 'is_active' => true, 'agency_id' => $this->agency->id]);
    }

    #[TestWith(['viewer'])]
    #[TestWith(['administrator'])]
    public function test_the_token_popup_lists_each_demand_letter_section_with_its_files_checks_and_explanations(string $role): void
    {
        $token = $this->demandLetterToken();
        $letters = $this->requirement($this->demandLetterSubmission, 'Demand letters and authorization');
        $file = $this->attach($token, $letters, 'agency-demand-letter.pdf', status: DocumentReviewStatus::Missing);
        $checkpoint = $letters->checkpoints->first();
        $file->checklistItem->checkpointReviews()->create(['document_checkpoint_id' => $checkpoint->id, 'status' => DocumentReviewStatus::Missing, 'remark' => 'Add the company seal.']);
        $this->attach($token, $this->requirement($this->demandLetterSubmission, 'Recommended worker'), 'worker-one.pdf', slot: 1);
        $token->checklistItems()->create(['document_requirement_id' => $this->requirement($this->demandLetterSubmission, 'Company projects')->id, 'exception_reason' => 'The company is new and has no projects yet.']);

        $response = $this->actingAs($this->staff($role))->get(route('tokens.modal', $token));

        $response->assertOk()
            ->assertSee('data-required-documents', false)
            ->assertSeeText('Required documents')
            ->assertSeeText('2 of 10 required documents provided, 1 explained')
            ->assertSeeText('Demand letters and authorization')
            ->assertSeeText('Ref. 1–3')
            ->assertSeeText('agency-demand-letter.pdf')
            ->assertSee('href="'.route('documents.download', $file).'"', false)
            ->assertSeeText($checkpoint->label)
            ->assertSeeText('Add the company seal.')
            ->assertSeeText('Missing')
            ->assertSeeText('Recommended Worker 1')
            ->assertSeeText('Recommended worker')
            ->assertSeeText('worker-one.pdf')
            ->assertSeeText('The company is new and has no projects yet.')
            ->assertSeeText('Optional')
            ->assertSeeText('Nothing uploaded.');
    }

    #[TestWith(['viewer'])]
    #[TestWith(['administrator'])]
    public function test_the_token_popup_lists_the_visa_attestation_documents(string $role): void
    {
        $token = $this->visaAttestationToken();
        $letter = $this->attach($token, $this->requirement($this->visaAttestation, 'Application letters'), 'application-letter.pdf', status: DocumentReviewStatus::Verified);

        $response = $this->actingAs($this->staff($role))->get(route('tokens.modal', $token));

        $response->assertOk()
            ->assertSeeText('1 of 6 required documents provided')
            ->assertSeeText('Application letters')
            ->assertSeeText('application-letter.pdf')
            ->assertSee('href="'.route('documents.preview', $letter).'"', false)
            ->assertSeeText('Verified')
            ->assertSeeText('Visa and passport')
            ->assertDontSeeText('Wage records');
    }

    public function test_a_restricted_file_is_named_for_every_staff_member_but_opens_only_for_administrators(): void
    {
        $token = $this->visaAttestationToken();
        $passport = $this->attach($token, $this->requirement($this->visaAttestation, 'Visa and passport'), 'worker-passport.pdf');

        $this->actingAs($this->staff('viewer'))->get(route('tokens.modal', $token))
            ->assertOk()
            ->assertSeeText('worker-passport.pdf')
            ->assertSeeText('Restricted — administrators only')
            ->assertDontSee(route('documents.download', $passport), false)
            ->assertDontSee(route('documents.preview', $passport), false);

        $this->actingAs($this->staff('administrator'))->get(route('tokens.modal', $token))
            ->assertOk()
            ->assertSeeText('worker-passport.pdf')
            ->assertDontSeeText('Restricted — administrators only')
            ->assertSee('href="'.route('documents.download', $passport).'"', false);
    }

    public function test_the_popup_previews_the_documents_of_the_tokens_own_category_and_opens_the_first_unrestricted_one(): void
    {
        $token = $this->visaAttestationToken();
        $passport = $this->attach($token, $this->requirement($this->visaAttestation, 'Visa and passport'), 'worker-passport.pdf');
        $receipt = $this->attach($token, $this->requirement($this->visaAttestation, 'Payment receipt'), 'receipt.pdf');

        $previews = $this->previews($this->actingAs($this->staff('administrator'))->get(route('tokens.modal', $token))->assertOk()
            ->assertSee('aria-label="Visa Attestation document previews"', false)->getContent());

        $this->assertStringContainsString('src="'.route('documents.preview', $receipt).'"', $previews['Payment receipt']['html']);
        $this->assertStringContainsString('src="'.route('documents.preview', $passport).'"', $previews['Visa and passport']['html']);
        $this->assertStringContainsString('Not uploaded', $previews['BOESL confirmation']['html']);
        $this->assertSame(['Payment receipt'], array_keys(array_filter($previews, fn (array $preview): bool => $preview['open'])));
        $this->assertArrayNotHasKey('Confirmation Letter', $previews);
        $this->assertArrayNotHasKey('Demand Letter', $previews);

        $viewerPreviews = $this->previews($this->actingAs($this->staff('viewer'))->get(route('tokens.modal', $token))->getContent());
        $this->assertStringContainsString('Restricted — administrators only', $viewerPreviews['Visa and passport']['html']);
        $this->assertStringNotContainsString('<iframe', $viewerPreviews['Visa and passport']['html']);
    }

    public function test_the_popup_never_opens_a_restricted_document_by_itself(): void
    {
        $token = $this->visaAttestationToken();
        $this->attach($token, $this->requirement($this->visaAttestation, 'Visa and passport'), 'worker-passport.pdf');

        $previews = $this->previews($this->actingAs($this->staff('administrator'))->get(route('tokens.modal', $token))->getContent());

        $this->assertNotEmpty($previews);
        $this->assertSame([], array_filter($previews, fn (array $preview): bool => $preview['open']));
    }

    public function test_the_popup_of_a_category_without_a_checklist_names_the_category_when_nothing_is_uploaded(): void
    {
        $category = TokenCategory::create(['name' => 'Change Pre Worker', 'code' => 'CPW', 'is_active' => true]);

        $this->actingAs($this->staff('viewer'))->get(route('tokens.modal', $this->token($category, ['required_worker_changes' => 2])))
            ->assertOk()->assertSeeText('No Change Pre Worker document has been uploaded.');
    }

    public function test_the_token_page_shows_the_read_only_list_to_other_staff_and_the_review_to_administrators(): void
    {
        $token = $this->demandLetterToken();
        $this->attach($token, $this->requirement($this->demandLetterSubmission, 'Employment contract'), 'contract.pdf');

        foreach (['viewer', 'data-entry'] as $role) {
            $this->actingAs($this->staff($role))->get(route('tokens.show', $token))
                ->assertOk()
                ->assertSee('data-required-documents', false)
                ->assertSeeText('contract.pdf')
                ->assertDontSee('data-review-form', false);
        }

        $this->actingAs($this->staff('administrator'))->get(route('tokens.show', $token))
            ->assertOk()
            ->assertSee('data-review-form', false)
            ->assertSeeText('contract.pdf')
            ->assertDontSee('data-required-documents', false);
    }

    public function test_a_category_without_a_checklist_shows_no_required_documents(): void
    {
        $category = TokenCategory::create(['name' => 'Change Pre Worker', 'code' => 'CPW', 'is_active' => true]);
        $token = $this->token($category, ['required_worker_changes' => 2]);
        $viewer = $this->staff('viewer');

        $this->actingAs($viewer)->get(route('tokens.modal', $token))->assertOk()->assertDontSee('data-required-documents', false);
        $this->actingAs($viewer)->get(route('tokens.show', $token))->assertOk()->assertDontSee('data-required-documents', false);
    }

    public function test_an_explanation_in_the_token_history_is_shown_without_a_document_link(): void
    {
        $token = $this->demandLetterToken();
        $token->activities()->create([
            'event' => TokenActivityEvent::DocumentUploaded, 'actor_id' => $this->agencyUser->id, 'actor_agency_id' => $this->agency->id,
            'changes' => ['documents' => [[
                'type' => Document::CHECKLIST_TYPE, 'label' => 'Company projects', 'name' => 'Explained why the document is not available',
                'version' => null, 'replaced_version' => null, 'document_id' => null, 'replaced_document_id' => null, 'exception' => true,
            ]]],
        ]);
        $viewer = $this->staff('viewer');

        $this->actingAs($viewer)->get(route('tokens.modal', $token))->assertOk()->assertSeeText('Explained why the document is not available');
        $this->actingAs($viewer)->get(route('tokens.show', $token))->assertOk()->assertSeeText('Explained why the document is not available');
    }

    /** @return array<string, array{open: bool, html: string}> The preview sections of the pop-up by title. */
    private function previews(string $html): array
    {
        preg_match_all('/<details class="token-document-slot" data-document-preview([^>]*)>(.*?)<\/details>/s', $html, $sections, PREG_SET_ORDER);

        return collect($sections)->mapWithKeys(function (array $section): array {
            preg_match('/<strong class="d-block">(.*?)<\/strong>/', $section[2], $title);

            return [$title[1] => ['open' => str_contains($section[1], 'open'), 'html' => $section[2]]];
        })->all();
    }

    private function demandLetterToken(): Token
    {
        return $this->token($this->demandLetterSubmission, ['demanded_workers' => 5, 'recommended_workers' => 1]);
    }

    private function visaAttestationToken(): Token
    {
        return $this->token($this->visaAttestation, ['required_visa_attestation' => 2]);
    }

    /** @param array<string, mixed> $attributes */
    private function token(TokenCategory $category, array $attributes): Token
    {
        return Token::create([
            'token_number' => $category->code.'-'.fake()->unique()->numerify('########'), 'token_category_id' => $category->id,
            'company_id' => $this->company->id, 'agency_id' => $this->agency->id, 'received_on' => today(),
            'submitted_via' => 'portal', 'file_status' => 'pending', 'is_draft' => false, 'created_by' => $this->agencyUser->id,
        ] + $attributes);
    }

    /** Stores one file in the token's section (or recommended worker's copy) with that review status. */
    private function attach(Token $token, DocumentRequirement $requirement, string $fileName, int $slot = 0, DocumentReviewStatus $status = DocumentReviewStatus::Pending): Document
    {
        $item = TokenChecklistItem::create(['token_id' => $token->id, 'document_requirement_id' => $requirement->id, 'recommended_worker' => $slot, 'status' => $status]);
        $path = 'documents/tokens/'.$token->id.'/checklist/'.$fileName;
        Storage::disk('local')->put($path, '%PDF-1.4');

        return Document::create([
            'token_id' => $token->id, 'token_checklist_item_id' => $item->id, 'type' => Document::CHECKLIST_TYPE, 'version' => 1,
            'original_name' => $fileName, 'path' => $path, 'mime_type' => 'application/pdf', 'size' => 8, 'uploaded_by' => $this->agencyUser->id,
        ]);
    }

    private function requirement(TokenCategory $category, string $name): DocumentRequirement
    {
        return $category->documentRequirements()->with('checkpoints')->where('name', $name)->sole();
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role], ['label' => ucwords(str_replace('-', ' ', $role))])->id, 'is_active' => true]);
    }
}
