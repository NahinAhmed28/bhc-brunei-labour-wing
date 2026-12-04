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
use App\Models\TokenFeedback;
use App\Models\User;
use App\Services\TokenChecklistService;
use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PortalDemandLetterChecklistTest extends TestCase
{
    use RefreshDatabase;

    private TokenCategory $category;

    private Company $company;

    private Agency $agency;

    private User $portal;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        (new DocumentRequirementSeeder)->seedDemandLetterSubmission();
        $this->category->load('documentRequirements.checkpoints');
        $this->company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $this->agency = Agency::create(['name' => 'Dhaka Agency', 'is_active' => true]);
        $this->portal = $this->agencyUser($this->agency);
        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'administrator'], ['label' => 'Administrator'])->id, 'is_active' => true]);
    }

    public function test_the_form_offers_each_section_its_checklist_lines_and_a_copy_per_recommended_worker(): void
    {
        $worker = $this->requirement('Recommended worker');

        $response = $this->actingAs($this->portal)->get(route('portal.tokens.create'));

        $response->assertOk()
            ->assertSeeInOrder(['Company and agency details', 'Recruitment details', 'Document uploads', 'Review and submit'])
            ->assertSee('name="recommended_workers"', false)
            ->assertDontSee('name="pre_selected"', false)
            ->assertSee('name="documents['.$this->requirement('Demand letters and authorization')->id.']"', false)
            ->assertSee('name="documents['.$worker->id.'-1]"', false)
            ->assertSee('name="documents['.$worker->id.'-2]"', false)
            ->assertSee('data-recommended-slot="2"', false)
            ->assertSeeText('Recommended Worker 1')
            ->assertSeeText('Recommended Worker 2')
            ->assertSeeText('Company demand letter (with contact number and email of the recruiting officer)')
            ->assertSeeText('Previous Employment Pass (if previously employed in Brunei)')
            ->assertSee('name="exception_reasons['.$this->requirement('Salary and wage records')->id.']"', false)
            ->assertDontSee('name="exception_reasons['.$this->requirement('Employment contract')->id.']"', false)
            ->assertSeeText('Use a file already verified for this company')
            ->assertSee('name="reused_documents['.$this->requirement('Company profile and registration')->id.']"', false)
            ->assertSee('data-holds-demand-letter="1"', false)
            ->assertSee('value="draft" formnovalidate', false);
    }

    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    public function test_a_draft_is_completed_and_submitted_with_the_documents_of_each_recommended_worker(int $recommended): void
    {
        $worker = $this->requirement('Recommended worker');
        $this->actingAs($this->portal)->post(route('portal.tokens.store'), [
            'action' => 'draft', 'company_id' => $this->company->id, 'token_category_id' => $this->category->id,
            'demanded_workers' => 10, 'recommended_workers' => $recommended,
            'documents' => [$this->requirement('Demand letters and authorization')->id => $this->pdf('letters.pdf')],
        ])->assertSessionHasNoErrors();
        $draft = Token::withDrafts()->sole();
        $this->assertTrue($draft->is_draft);
        $this->assertSame($recommended, $draft->recommended_workers);

        $documents = $this->completeDocuments($recommended);
        unset($documents[$this->requirement('Demand letters and authorization')->id]);
        $response = $this->put(route('portal.tokens.update', $draft), [
            'action' => 'submit', 'token_category_id' => $this->category->id, 'demanded_workers' => 10,
            'recommended_workers' => $recommended, 'documents' => $documents,
        ])->assertSessionHasNoErrors();

        $token = Token::sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $token));
        $this->assertFalse($token->is_draft);
        $this->assertSame($recommended, $token->recommended_workers);
        $this->assertSame($recommended > 0, $token->pre_selected);
        $workerItems = $token->checklistItems()->where('document_requirement_id', $worker->id)->orderBy('recommended_worker')->with('documents')->get();
        $this->assertSame($recommended === 0 ? [] : range(1, $recommended), $workerItems->pluck('recommended_worker')->all());
        $this->assertSame(array_map(fn (int $slot): string => 'worker-'.$slot.'.pdf', $recommended === 0 ? [] : range(1, $recommended)), $workerItems->map(fn (TokenChecklistItem $item): string => $item->documents->sole()->original_name)->all());
        $this->assertSame(10 + $recommended, $token->checklistItems()->count());
        $this->assertTrue($token->checklistItems()->get()->every(fn (TokenChecklistItem $item): bool => $item->status === DocumentReviewStatus::Pending));
        $page = $this->get(route('portal.tokens.show', $token))->assertOk()->assertSeeText('Recommended workers');
        if ($recommended === 0) {
            $page->assertDontSeeText('Recommended Worker 1');
        } else {
            $page->assertSeeText('Recommended Worker '.$recommended);
        }
    }

    #[TestWith(['WR'])]
    #[TestWith(['O'])]
    public function test_other_non_visa_categories_show_the_shared_checklist_and_numbered_worker_sections(string $code): void
    {
        $this->category = TokenCategory::create(['name' => 'Other service '.$code, 'code' => $code, 'is_active' => true]);
        (new DocumentRequirementSeeder)->seedStandardChecklists();
        $this->category->load('documentRequirements.checkpoints');
        $worker = $this->requirement('Recommended worker');
        $draft = Token::create([
            'token_number' => 'DRAFT-'.$code.'-FORM', 'token_category_id' => $this->category->id,
            'company_id' => $this->company->id, 'agency_id' => $this->agency->id, 'received_on' => today(),
            'recommended_workers' => 2, 'submitted_via' => 'portal', 'file_status' => 'pending',
            'is_draft' => true, 'created_by' => $this->portal->id,
        ]);

        $response = $this->actingAs($this->portal)->get(route('portal.tokens.edit', $draft));

        $response->assertOk()
            ->assertSeeInOrder(['11. Recommended Worker 1', '12. Recommended Worker 2'])
            ->assertSee('name="documents['.$worker->id.'-2]"', false)
            ->assertSee('name="reused_documents['.$this->requirement('Company profile and registration')->id.']"', false)
            ->assertSeeText('Company X Form or 16/17 licence');
        $this->assertMatchesRegularExpression('/data-portal-fields="recommended-workers"\s*>/', $response->getContent());
        $this->assertMatchesRegularExpression('/name="recommended_workers"[^>]*\srequired/', $response->getContent());
    }

    public function test_a_missing_section_or_recommended_worker_document_keeps_the_application_as_a_draft(): void
    {
        $documents = $this->completeDocuments(1);
        $jobCentre = $this->requirement('Job Centre approval');
        $workerKey = $this->requirement('Recommended worker')->id.'-1';
        unset($documents[$jobCentre->id], $documents[$workerKey]);

        $response = $this->actingAs($this->portal)->post(route('portal.tokens.store'), $this->payload(1, $documents));

        $draft = Token::withDrafts()->sole();
        $this->assertTrue($draft->is_draft);
        $response->assertRedirect(route('portal.tokens.edit', $draft))->assertSessionHasErrors([
            'documents.'.$jobCentre->id => 'Upload the Job Centre approval document.',
            'documents.'.$workerKey => 'Upload the Recommended Worker 1 document.',
        ]);
        $session = config('session.cookie');
        $this->withCookie($session, $response->getCookie($session)->getValue())->get(route('portal.tokens.edit', $draft))
            ->assertSeeText('Upload the Job Centre approval document.')
            ->assertSee('data-initial-step="3"', false);
    }

    public function test_the_number_of_recommended_workers_is_required_on_submission_and_limits_their_documents(): void
    {
        $workerKey = $this->requirement('Recommended worker')->id.'-2';
        $payload = $this->payload(1, $this->completeDocuments(1));
        unset($payload['recommended_workers']);

        $this->actingAs($this->portal)->post(route('portal.tokens.store'), $payload)
            ->assertSessionHasErrors(['recommended_workers' => 'Choose how many recommended workers this application has.']);

        $payload['recommended_workers'] = 1;
        $payload['documents'][$workerKey] = $this->pdf('third-party.pdf');
        $this->post(route('portal.tokens.store'), $payload)
            ->assertSessionHasErrors(['documents.'.$workerKey => 'Recommended Worker 2 is not part of this application. Check the number of recommended workers.']);
        $this->post(route('portal.tokens.store'), $this->payload(3, $this->completeDocuments(2)))->assertSessionHasErrors('recommended_workers');
        $this->assertDatabaseCount('tokens', 0);
    }

    public function test_an_explanation_replaces_a_document_only_where_the_checklist_allows_it(): void
    {
        $wages = $this->requirement('Salary and wage records');
        $contract = $this->requirement('Employment contract');
        $documents = $this->completeDocuments(0);
        unset($documents[$wages->id]);

        $this->actingAs($this->portal)->post(route('portal.tokens.store'), $this->payload(0, $documents) + [
            'exception_reasons' => [$contract->id => 'The contract is not signed yet.'],
        ])->assertSessionHasErrors(['exception_reasons.'.$contract->id => 'Employment contract: upload the document. It cannot be explained instead.']);
        $this->assertDatabaseCount('tokens', 0);

        $response = $this->post(route('portal.tokens.store'), $this->payload(0, $documents) + [
            'exception_reasons' => [$wages->id => 'The company hired its first Bangladeshi workers this month.'],
        ]);

        $token = Token::sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $token));
        $item = $token->checklistItems()->where('document_requirement_id', $wages->id)->sole();
        $this->assertSame('The company hired its first Bangladeshi workers this month.', $item->exception_reason);
        $this->assertSame(0, $item->documents()->count());
        $this->get(route('portal.tokens.show', $token))->assertSeeText('The company hired its first Bangladeshi workers this month.');
    }

    public function test_a_company_document_verified_on_an_earlier_application_can_be_reused_and_opened_from_the_new_one(): void
    {
        $profile = $this->requirement('Company profile and registration');
        $earlier = $this->submittedToken($this->portal, $this->company);
        $verified = $this->sectionDocument($earlier, $profile, 'company-profile.pdf', DocumentReviewStatus::Verified);
        $documents = $this->completeDocuments(0);
        unset($documents[$profile->id]);

        $this->actingAs($this->portal)->get(route('portal.tokens.create'))
            ->assertSee('<option value="'.$verified->id.'" data-company-id="'.$this->company->id.'"', false);
        $response = $this->post(route('portal.tokens.store'), $this->payload(0, $documents) + [
            'attested_source' => [$profile->id => 'portal'],
            'reused_documents' => [$profile->id => $verified->id],
            'reuse_confirmed' => [$profile->id => true],
        ]);

        $token = Token::query()->whereKeyNot($earlier->id)->sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $token));
        $item = $token->checklistItems()->where('document_requirement_id', $profile->id)->sole();
        $this->assertSame($verified->id, $item->attested_document_id);
        $this->assertSame(DocumentReviewStatus::Pending, $item->status);
        $this->get(route('portal.tokens.show', $token))->assertSeeText('Reused verified file')->assertSeeText($earlier->token_number);
        $this->get(route('portal.tokens.documents.preview', [$token, $verified]))->assertOk();
        $this->get(route('portal.tokens.documents.download', [$token, $verified]))->assertOk();
    }

    #[TestWith(['another agency'])]
    #[TestWith(['not verified'])]
    #[TestWith(['another company'])]
    #[TestWith(['uploaded as well'])]
    public function test_only_this_agencys_verified_documents_for_the_same_company_can_be_reused(string $problem): void
    {
        $profile = $this->requirement('Company profile and registration');
        $owner = $problem === 'another agency' ? $this->agencyUser(Agency::create(['name' => 'Other Agency', 'is_active' => true])) : $this->portal;
        $company = $problem === 'another company' ? Company::create(['name' => 'Other Company', 'is_active' => true]) : $this->company;
        $earlier = $this->submittedToken($owner, $company);
        $document = $this->sectionDocument($earlier, $profile, 'company-profile.pdf', $problem === 'not verified' ? DocumentReviewStatus::Pending : DocumentReviewStatus::Verified);
        $documents = $this->completeDocuments(0);
        if ($problem !== 'uploaded as well') {
            unset($documents[$profile->id]);
        }

        $response = $this->actingAs($this->portal)->post(route('portal.tokens.store'), $this->payload(0, $documents) + [
            'attested_source' => [$profile->id => 'portal'],
            'reused_documents' => [$profile->id => $document->id],
        ]);

        $response->assertSessionHasErrors(['reused_documents.'.$profile->id => $problem === 'uploaded as well'
            ? 'Company profile and registration: reuse a verified document or upload a new file, not both.'
            : 'Company profile and registration: choose one of your verified documents for this company.']);
        $this->assertSame(1, Token::withDrafts()->count());
    }

    public function test_the_separate_demand_letter_upload_is_not_offered_when_the_checklist_holds_the_demand_letter(): void
    {
        $payload = $this->payload(0, $this->completeDocuments(0)) + ['demand_letter' => $this->pdf('demand.pdf')];

        $this->actingAs($this->portal)->post(route('portal.tokens.store'), $payload)
            ->assertSessionHasErrors(['demand_letter' => 'Upload the demand letter in its section of the required documents.']);
        $this->assertDatabaseCount('tokens', 0);

        $this->post(route('portal.tokens.store'), ['action' => 'draft'] + $this->payload(0, []))->assertSessionHasNoErrors();
        $form = $this->get(route('portal.tokens.edit', Token::withDrafts()->sole()))
            ->assertSee('name="demand_letter" accept=".pdf,application/pdf" data-max-bytes="'.(10 * 1024 * 1024).'" data-max-label="10 MB" disabled', false);
        $this->assertMatchesRegularExpression('/data-demand-letter-field\s+hidden/', $form->getContent());
    }

    public function test_a_returned_section_is_the_only_one_reopened_and_shows_the_remark_on_each_checklist_line(): void
    {
        $letters = $this->requirement('Demand letters and authorization');
        $contract = $this->requirement('Employment contract');
        $token = $this->returnedToken([$letters->id => ['Authorization letter' => ['invalid', 'The authorization letter is not signed.']]]);

        $this->actingAs($this->portal)->get(route('portal.tokens.show', $token))
            ->assertSeeText('The authorization letter is not signed.')
            ->assertSeeText('Invalid');
        $this->get(route('portal.tokens.edit', $token))
            ->assertSee('data-initial-step="3"', false)
            ->assertSee('name="documents['.$letters->id.']"', false)
            ->assertDontSee('name="documents['.$contract->id.']"', false)
            ->assertDontSee('name="recommended_workers"', false)
            ->assertSee('data-fixed-recommended-workers="1"', false)
            ->assertSeeText('The authorization letter is not signed.');

        $this->put(route('portal.tokens.update', $token), [
            'action' => 'save', 'demanded_workers' => 10, 'documents' => [$contract->id => $this->pdf('changed.pdf')],
        ])->assertSessionHasErrors(['documents.'.$contract->id => 'Employment contract is not open for correction.']);

        $response = $this->put(route('portal.tokens.update', $token), [
            'action' => 'resubmit', 'demanded_workers' => 10, 'recommended_workers' => 2,
            'documents' => [$letters->id => $this->pdf('signed-letters.pdf')],
        ]);

        $response->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $token));
        $token->refresh();
        $this->assertSame(1, $token->recommended_workers);
        $this->assertNotNull(TokenFeedback::sole()->resubmitted_at);
        $item = $token->checklistItems()->where('document_requirement_id', $letters->id)->with(['documents', 'checkpointReviews.checkpoint'])->sole();
        $this->assertSame('signed-letters.pdf', $item->documents->sole()->original_name);
        $this->assertSame(DocumentReviewStatus::Pending, $item->status);
        $this->assertSame(['verified', 'verified', 'pending'], $item->checkpointReviews->sortBy('checkpoint.display_order')->map(fn ($review): string => $review->status->value)->values()->all());
        $this->assertSame(DocumentReviewStatus::Verified, $token->checklistItems()->where('document_requirement_id', $contract->id)->sole()->status);
    }

    public function test_explaining_a_section_marked_missing_on_a_returned_token_counts_as_its_correction(): void
    {
        $projects = $this->requirement('Company projects');
        $token = $this->returnedToken([$projects->id => ['Projects completed and upcoming projects (with pictures)' => ['missing', 'Add the project pictures.']]]);
        $file = $token->checklistItems()->where('document_requirement_id', $projects->id)->sole()->documents()->sole();

        $response = $this->actingAs($this->portal)->put(route('portal.tokens.update', $token), [
            'action' => 'resubmit', 'demanded_workers' => 10, 'remove_documents' => [$file->id],
            'exception_reasons' => [$projects->id => 'The company is new and has no completed projects yet.'],
        ]);

        $response->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $token));
        $item = $token->checklistItems()->where('document_requirement_id', $projects->id)->sole();
        $this->assertSame('The company is new and has no completed projects yet.', $item->exception_reason);
        $this->assertSame(DocumentReviewStatus::Pending, $item->status);
        $this->assertNotNull(TokenFeedback::sole()->resubmitted_at);
        $this->get(route('portal.tokens.show', $token))->assertOk()->assertSeeText('The company is new and has no completed projects yet.');
    }

    public function test_a_closed_section_whose_explanation_was_accepted_is_shown_as_explained(): void
    {
        $letters = $this->requirement('Demand letters and authorization');
        $wages = $this->requirement('Salary and wage records');
        $token = $this->returnedToken(
            [$letters->id => ['Authorization letter' => ['invalid', 'The authorization letter is not signed.']]],
            [$wages->id => 'The company hired its first Bangladeshi workers this month.'],
        );

        $content = $this->actingAs($this->portal)->get(route('portal.tokens.edit', $token))->assertOk()
            ->assertDontSee('name="exception_reasons['.$wages->id.']"', false)
            ->assertSeeText('The company hired its first Bangladeshi workers this month.')
            ->getContent();

        $this->assertStringContainsString('data-server-provided="explained" data-server-state="Explained why it is not available"', $this->rowTag($content, (string) $wages->id));
        $this->assertMatchesRegularExpression('/data-review-row="'.$wages->id.'"[^>]*>\s*<div[^>]*>\s*<span[^>]*>[^<]*<\/span>\s*<span class="text-secondary" data-review-state>Explained why it is not available<\/span>/', $content);
    }

    public function test_the_review_lists_only_the_selected_categorys_documents_and_chosen_recommended_workers(): void
    {
        $other = TokenCategory::create(['name' => 'Other service', 'code' => 'O', 'is_active' => true]);
        (new DocumentRequirementSeeder)->seedStandardChecklists();
        $otherLetters = $other->documentRequirements()->where('name', 'Demand letters and authorization')->sole();
        $worker = $this->requirement('Recommended worker');

        $content = $this->actingAs($this->portal)->withSession(['_old_input' => ['token_category_id' => $this->category->id, 'recommended_workers' => 1]])
            ->get(route('portal.tokens.create'))->assertOk()->getContent();

        $reviewRows = preg_match_all('/<li [^>]*data-review-row="([^"]+)"/', $content, $matches) ? $matches[1] : [];
        $expected = $this->category->documentRequirements->flatMap(fn (DocumentRequirement $requirement): array => $requirement->per_recommended_worker ? [$requirement->id.'-1'] : [(string) $requirement->id])->all();
        $this->assertSame($expected, $reviewRows);
        $this->assertNotContains((string) $otherLetters->id, $reviewRows);
        $this->assertNotContains($worker->id.'-2', $reviewRows);
        $this->assertSame(1, substr_count($content, '1. Demand letters and authorization</span>'));
        $this->assertDoesNotMatchRegularExpression('/<[^>]*class="[^"]*\bd-(flex|block|grid|inline[\w-]*)\b[^"]*"[^>]*\shidden[\s>]/', $content, 'Bootstrap display utilities override the hidden attribute');
    }

    public function test_the_review_lists_no_documents_before_a_category_is_chosen(): void
    {
        $content = $this->actingAs($this->portal)->get(route('portal.tokens.create'))->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/<li [^>]*data-review-row="/', $content);
        $this->assertStringContainsString('<template data-review-row-template>', $content);
    }

    public function test_recommended_worker_sections_are_visible_and_enabled_without_javascript(): void
    {
        $worker = $this->requirement('Recommended worker');
        $this->actingAs($this->portal)->post(route('portal.tokens.store'), ['action' => 'draft'] + $this->payload(0, []))->assertSessionHasNoErrors();

        $content = $this->get(route('portal.tokens.edit', Token::withDrafts()->sole()))->assertOk()
            ->assertSeeText('Only for applications with at least 2 recommended workers')
            ->getContent();

        $this->assertMatchesRegularExpression('/<fieldset class="checklist-category" data-checklist-category="'.$this->category->id.'" data-worker-field="demanded_workers"\s*>/', $content);
        foreach (TokenChecklistService::slotsFor($worker) as $slot) {
            $this->assertDoesNotMatchRegularExpression('/\s(hidden|disabled)[\s>]/', $this->rowTag($content, $worker->id.'-'.$slot), 'Recommended Worker '.$slot);
            $this->assertMatchesRegularExpression('/name="documents\['.$worker->id.'-'.$slot.'\]"[^>]*data-required-file\s*>/', $content, 'Recommended Worker '.$slot.' is not required by the browser');
        }
    }

    public function test_files_of_a_recommended_worker_no_longer_on_a_draft_can_be_removed(): void
    {
        $worker = $this->requirement('Recommended worker');
        $this->actingAs($this->portal)->post(route('portal.tokens.store'), ['action' => 'draft'] + $this->payload(2, [
            $worker->id.'-1' => $this->pdf('worker-1.pdf'), $worker->id.'-2' => $this->pdf('worker-2.pdf'),
        ]))->assertSessionHasNoErrors();
        $draft = Token::withDrafts()->sole();
        $this->put(route('portal.tokens.update', $draft), ['action' => 'draft', 'token_category_id' => $this->category->id, 'demanded_workers' => 10, 'recommended_workers' => 1])
            ->assertSessionHasNoErrors();
        $file = $draft->checklistItems()->where('recommended_worker', 2)->sole()->documents()->sole();

        $content = $this->get(route('portal.tokens.edit', $draft))->assertOk()
            ->assertSeeText('No longer required — remove these files')
            ->assertSee('name="remove_documents[]" value="'.$file->id.'"', false)
            ->getContent();

        $row = $this->rowTag($content, $worker->id.'-2');
        $this->assertStringContainsString('data-removable-files', $row);
        $this->assertDoesNotMatchRegularExpression('/\s(hidden|disabled)[\s>]/', $row);
        $this->assertMatchesRegularExpression('/data-no-longer-required\s*>/', $content);
        $this->assertMatchesRegularExpression('/<fieldset data-upload-controls\s+hidden disabled\s*>/', $content);

        $this->put(route('portal.tokens.update', $draft), [
            'action' => 'draft', 'token_category_id' => $this->category->id, 'demanded_workers' => 10, 'recommended_workers' => 1,
            'remove_documents' => [$file->id],
        ])->assertSessionHasNoErrors();
        $this->assertNotNull($file->fresh()->superseded_at);
        $this->assertDoesNotMatchRegularExpression('/data-no-longer-required\s*>/', $this->get(route('portal.tokens.edit', $draft))->getContent());
    }

    public function test_the_demand_letter_section_is_always_required_and_cannot_be_explained(): void
    {
        $letters = $this->requirement('Demand letters and authorization');
        $letters->update(['is_required' => false, 'allows_exception' => true]);

        $content = $this->actingAs($this->portal)->get(route('portal.tokens.create'))->assertOk()
            ->assertDontSee('name="exception_reasons['.$letters->id.']"', false)
            ->assertSee('data-required-badge>Required</span>', false)
            ->getContent();

        $this->assertStringContainsString('data-required="1"', $this->rowTag($content, (string) $letters->id));
        $this->assertSame(1, substr_count($content, 'data-required-badge'));
    }

    /** The opening tag of the upload row with that row key on the portal form. */
    private function rowTag(string $content, string $key): string
    {
        $this->assertSame(1, preg_match('/<fieldset[^>]*data-checklist-requirement="'.preg_quote($key, '/').'"[^>]*>/', $content, $match), 'row '.$key);

        return $match[0];
    }

    /**
     * A DLS application with one recommended worker, submitted with every document, reviewed line by line
     * and returned: the given checklist lines get the given status and remark, every other line is verified.
     * Sections in $explained are submitted with that explanation instead of a file.
     *
     * @param  array<int, array<string, array{string, string}>>  $checks  [requirement id => [checkpoint label => [status, remark]]]
     * @param  array<int, string>  $explained  [requirement id => explanation]
     */
    private function returnedToken(array $checks, array $explained = []): Token
    {
        $this->actingAs($this->portal)->post(route('portal.tokens.store'), $this->payload(1, array_diff_key($this->completeDocuments(1), $explained)) + ['exception_reasons' => $explained])->assertSessionHasNoErrors();
        $token = Token::sole();
        $items = [];
        foreach (TokenChecklistService::rows($token) as ['key' => $key, 'requirement' => $requirement]) {
            $items[$key] = ['remark' => null, 'checks' => $requirement->checkpoints->mapWithKeys(fn ($checkpoint): array => [$checkpoint->id => [
                'status' => $checks[$key][$checkpoint->label][0] ?? 'verified',
                'remark' => $checks[$key][$checkpoint->label][1] ?? null,
            ]])->all()];
        }
        TokenChecklistService::saveReview($token, ['items' => $items, 'payment_status' => 'verified'], $this->admin);
        TokenFeedback::create(['token_id' => $token->id, 'round' => 1, 'message' => 'Please correct the documents.', 'created_by' => $this->admin->id]);
        $token->update(['file_status' => 'returned']);

        return $token->fresh();
    }

    /** A submitted DLS token of that agency user's agency for that company. */
    private function submittedToken(User $owner, Company $company): Token
    {
        return Token::create([
            'token_number' => 'DLS-'.fake()->unique()->numerify('########'), 'token_category_id' => $this->category->id,
            'company_id' => $company->id, 'agency_id' => $owner->agency_id, 'received_on' => today(), 'demanded_workers' => 5,
            'recommended_workers' => 0, 'submitted_via' => 'portal', 'file_status' => 'pending', 'is_draft' => false, 'created_by' => $owner->id,
        ]);
    }

    /** A section of the token with that status and one stored file, which is returned. */
    private function sectionDocument(Token $token, DocumentRequirement $requirement, string $fileName, DocumentReviewStatus $status): Document
    {
        $item = $token->checklistItems()->create(['document_requirement_id' => $requirement->id, 'status' => $status]);
        $path = 'documents/tokens/'.$token->id.'/checklist/'.$fileName;
        Storage::disk('local')->put($path, '%PDF-1.4');

        return Document::create([
            'token_id' => $token->id, 'token_checklist_item_id' => $item->id, 'type' => Document::CHECKLIST_TYPE, 'version' => 1,
            'original_name' => $fileName, 'path' => $path, 'mime_type' => 'application/pdf', 'size' => 8, 'uploaded_by' => $token->created_by,
        ]);
    }

    /**
     * A file for every required section and every recommended worker, keyed by row key.
     *
     * @return array<string, UploadedFile>
     */
    private function completeDocuments(int $recommended): array
    {
        $documents = [];
        foreach ($this->category->documentRequirements as $requirement) {
            if ($requirement->per_recommended_worker) {
                foreach ($recommended === 0 ? [] : range(1, $recommended) as $slot) {
                    $documents[$requirement->id.'-'.$slot] = $this->pdf('worker-'.$slot.'.pdf');
                }
            } elseif ($requirement->is_required) {
                $documents[$requirement->id] = $this->pdf('section-'.$requirement->display_order.'.pdf');
            }
        }

        return $documents;
    }

    /**
     * @param  array<string, UploadedFile>  $documents
     * @return array<string, mixed>
     */
    private function payload(int $recommended, array $documents): array
    {
        return [
            'company_id' => $this->company->id, 'token_category_id' => $this->category->id,
            'demanded_workers' => 10, 'recommended_workers' => $recommended, 'documents' => $documents,
        ];
    }

    private function agencyUser(Agency $agency): User
    {
        return User::factory()->create(['role_id' => Role::where('name', 'agency')->sole()->id, 'is_active' => true, 'agency_id' => $agency->id]);
    }

    private function requirement(string $name): DocumentRequirement
    {
        return $this->category->documentRequirements->firstWhere('name', $name);
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 20, 'application/pdf');
    }
}
