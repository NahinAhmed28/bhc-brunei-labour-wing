<?php

namespace Tests\Feature;

use App\DocumentReviewStatus;
use App\Models\Agency;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentRequirement;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenActivity;
use App\Models\TokenCategory;
use App\Models\TokenFeedback;
use App\Models\User;
use App\TokenActivityEvent;
use App\TokenSubmissionStatus;
use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PortalChecklistCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private const FEEDBACK = 'Please replace the unsigned application letter.';

    public function test_returned_token_page_shows_the_feedback_and_the_remark_on_each_document(): void
    {
        Storage::fake('local');
        [$portal, $token] = $this->returnedApplication(['Application letters' => [DocumentReviewStatus::Invalid, 'The letter is not signed by the company.']]);

        $response = $this->actingAs($portal)->get(route('portal.tokens.show', $token));

        $response->assertSeeText('Returned for correction')
            ->assertSeeText(self::FEEDBACK)
            ->assertSeeText('The letter is not signed by the company.')
            ->assertSeeText('Invalid')
            ->assertSeeText('Verified')
            ->assertSee('href="'.route('portal.tokens.edit', $token).'"', false);
    }

    public function test_correction_form_opens_only_the_documents_that_need_fixing(): void
    {
        Storage::fake('local');
        [$portal, $token, $category] = $this->returnedApplication(['Application letters' => [DocumentReviewStatus::Invalid, 'Unsigned.']]);

        $response = $this->actingAs($portal)->get(route('portal.tokens.edit', $token));

        $response->assertSee('name="documents['.$this->requirement($category, 'Application letters')->id.']"', false)
            ->assertDontSee('name="documents['.$this->requirement($category, 'BOESL confirmation')->id.']"', false)
            ->assertSeeText('Verified by the High Commission. No change is needed.')
            ->assertSee('name="token_category_id"', false)
            ->assertSee('value="resubmit"', false);
    }

    public function test_a_new_upload_replaces_the_rejected_document_and_returns_it_to_pending(): void
    {
        Storage::fake('local');
        [$portal, $token, $category] = $this->returnedApplication(['Application letters' => [DocumentReviewStatus::Invalid, 'Unsigned.']]);
        $letters = $this->requirement($category, 'Application letters');
        $rejected = $this->currentDocument($token, $letters);

        $response = $this->actingAs($portal)->put(route('portal.tokens.update', $token), [
            'required_visa_attestation' => 3, 'action' => 'save', 'portal_notes' => 'Uploaded the signed letter.',
            'documents' => [$letters->id => $this->pdf('signed-application.pdf')],
        ]);

        $response->assertRedirect(route('portal.tokens.show', $token));
        $replacement = $this->currentDocument($token, $letters);
        $this->assertSame('signed-application.pdf', $replacement->original_name);
        $this->assertNotNull($rejected->fresh()->superseded_at);
        Storage::disk('local')->assertExists([$rejected->path, $replacement->path]);
        $this->assertSame(DocumentReviewStatus::Pending, $replacement->checklistItem->status);
        $activity = TokenActivity::where('event', TokenActivityEvent::DocumentUploaded)->sole();
        $this->assertSame('Uploaded the signed letter.', $activity->note);
        $this->assertSame([
            'type' => Document::CHECKLIST_TYPE, 'label' => 'Application letters', 'name' => 'signed-application.pdf', 'version' => 2,
            'replaced_version' => 1, 'document_id' => $replacement->id, 'replaced_document_id' => $rejected->id,
        ], $activity->changes['documents'][0]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'replace-document', 'record_id' => (string) $replacement->id, 'user_id' => $portal->id]);
    }

    public function test_a_verified_document_cannot_be_replaced(): void
    {
        Storage::fake('local');
        [$portal, $token, $category] = $this->returnedApplication(['Application letters' => [DocumentReviewStatus::Invalid, 'Unsigned.']]);
        $boesl = $this->requirement($category, 'BOESL confirmation');

        $response = $this->actingAs($portal)->put(route('portal.tokens.update', $token), [
            'required_visa_attestation' => 3, 'action' => 'save',
            'documents' => [$boesl->id => $this->pdf('another-confirmation.pdf')],
        ]);

        $response->assertSessionHasErrors(['documents.'.$boesl->id => 'BOESL confirmation is not open for correction.']);
        $this->assertDatabaseMissing('documents', ['original_name' => 'another-confirmation.pdf']);
    }

    public function test_a_multi_file_correction_adds_new_files_and_removes_the_rejected_ones(): void
    {
        Storage::fake('local');
        [$portal, $token, $category] = $this->returnedApplication(['Visa and passport' => [DocumentReviewStatus::Invalid, 'Worker 2 visa is blurred.']]);
        $visas = $this->requirement($category, 'Visa and passport');
        $blurred = Document::where('original_name', 'visa-2.pdf')->sole();

        $this->actingAs($portal)->put(route('portal.tokens.update', $token), [
            'required_visa_attestation' => 3, 'action' => 'save',
            'documents' => [$visas->id => [$this->pdf('visa-2-clear.pdf')]],
            'remove_documents' => [$blurred->id],
        ])->assertSessionHasNoErrors();

        $item = $token->checklistItems()->where('document_requirement_id', $visas->id)->sole();
        $this->assertSame(['visa-1.pdf', 'visa-2-clear.pdf'], $item->documents()->pluck('original_name')->all());
        $this->assertNotNull($blurred->fresh()->superseded_at);
        $this->assertSame(DocumentReviewStatus::Pending, $item->status);
    }

    public function test_resubmission_waits_until_every_rejected_document_is_replaced(): void
    {
        Storage::fake('local');
        [$portal, $token, $category] = $this->returnedApplication(['Application letters' => [DocumentReviewStatus::Invalid, 'Unsigned.']]);
        $letters = $this->requirement($category, 'Application letters');
        $error = ['documents.'.$letters->id => 'Replace the Application letters document marked invalid by the High Commission.'];

        $this->actingAs($portal)->put(route('portal.tokens.update', $token), ['required_visa_attestation' => 3, 'action' => 'resubmit'])
            ->assertRedirect(route('portal.tokens.edit', $token))
            ->assertSessionHasErrors($error);
        $this->post(route('portal.tokens.resubmit', $token), ['note' => 'Done'])->assertSessionHasErrors($error);
        $this->assertSame(TokenSubmissionStatus::ReturnedForCorrection, $token->fresh()->submissionStatus());

        $this->put(route('portal.tokens.update', $token), [
            'required_visa_attestation' => 3, 'action' => 'resubmit',
            'documents' => [$letters->id => $this->pdf('signed-application.pdf')],
        ])->assertRedirect(route('portal.tokens.show', $token))->assertSessionHas('success', 'Your changes were saved and the token was resubmitted for review.');

        $token->refresh();
        $this->assertSame(TokenSubmissionStatus::Resubmitted, $token->submissionStatus());
        $this->assertNotNull(TokenFeedback::sole()->resubmitted_at);
        $this->assertSame('pending', $token->file_status);
        $this->put(route('portal.tokens.update', $token), ['required_visa_attestation' => 3])->assertForbidden();
    }

    public function test_a_token_under_review_accepts_no_document_changes(): void
    {
        Storage::fake('local');
        [$portal, $token, $category] = $this->submittedApplication();
        $letters = $this->requirement($category, 'Application letters');

        $this->actingAs($portal)->put(route('portal.tokens.update', $token), [
            'required_visa_attestation' => 3, 'documents' => [$letters->id => $this->pdf('changed.pdf')],
        ])->assertForbidden();

        $this->assertDatabaseMissing('documents', ['original_name' => 'changed.pdf']);
    }

    /** @return array{User, Token, TokenCategory} */
    private function submittedApplication(): array
    {
        $company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $agency = Agency::create(['name' => 'Dhaka Agency', 'is_active' => true]);
        $category = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA', 'is_active' => true]);
        (new DocumentRequirementSeeder)->run();
        $category->load('documentRequirements');
        $portal = User::factory()->create(['role_id' => Role::where('name', 'agency')->sole()->id, 'is_active' => true, 'agency_id' => $agency->id]);
        $attested = $this->requirement($category, 'Attested demand letter');

        $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'required_visa_attestation' => 3,
            'documents' => [
                $this->requirement($category, 'Application letters')->id => $this->pdf('application.pdf'),
                $this->requirement($category, 'BOESL confirmation')->id => $this->pdf('boesl-confirmation.pdf'),
                $this->requirement($category, 'Visa and passport')->id => [$this->pdf('visa-1.pdf'), $this->pdf('visa-2.pdf')],
                $this->requirement($category, 'LD and insurance')->id => [$this->pdf('ld-insurance.pdf')],
                $attested->id => $this->pdf('attested-demand-copy.pdf'),
                $this->requirement($category, 'Payment receipt')->id => $this->pdf('receipt.pdf'),
            ],
            'attested_source' => [$attested->id => 'upload'],
        ])->assertSessionHasNoErrors();

        return [$portal, Token::sole(), $category];
    }

    /**
     * A submitted application the High Commission reviewed and returned: the given documents carry the
     * given status and remark, every other document is verified.
     *
     * @param  array<string, array{DocumentReviewStatus, string}>  $reviews
     * @return array{User, Token, TokenCategory}
     */
    private function returnedApplication(array $reviews): array
    {
        [$portal, $token, $category] = $this->submittedApplication();
        $reviewer = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'administrator'], ['label' => 'Administrator'])->id]);
        foreach ($token->checklistItems()->with('requirement')->get() as $item) {
            [$status, $remark] = $reviews[$item->requirement->name] ?? [DocumentReviewStatus::Verified, null];
            $item->update(['status' => $status, 'remark' => $remark, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()]);
        }
        TokenFeedback::create(['token_id' => $token->id, 'round' => 1, 'message' => self::FEEDBACK, 'created_by' => $reviewer->id]);
        $token->update(['file_status' => 'returned']);

        return [$portal, $token->fresh(), $category];
    }

    private function requirement(TokenCategory $category, string $name): DocumentRequirement
    {
        return $category->documentRequirements->firstWhere('name', $name);
    }

    private function currentDocument(Token $token, DocumentRequirement $requirement): Document
    {
        return $token->checklistItems()->where('document_requirement_id', $requirement->id)->sole()->documents()->with('checklistItem')->sole();
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 20, 'application/pdf');
    }
}
