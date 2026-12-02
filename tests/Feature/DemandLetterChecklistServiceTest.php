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
use App\Models\TokenChecklistCheckpoint;
use App\Models\TokenChecklistItem;
use App\Models\TokenFeedback;
use App\Models\User;
use App\Services\TokenChecklistService;
use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DemandLetterChecklistServiceTest extends TestCase
{
    use RefreshDatabase;

    private TokenCategory $category;

    private Agency $agency;

    private Company $company;

    private User $portal;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        (new DocumentRequirementSeeder)->seedDemandLetterSubmission();
        $this->category->load('documentRequirements.checkpoints');
        $this->agency = Agency::create(['name' => 'Dhaka Agency', 'is_active' => true]);
        $this->company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $this->portal = User::factory()->create(['role_id' => Role::where('name', 'agency')->sole()->id, 'is_active' => true, 'agency_id' => $this->agency->id]);
        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'administrator'], ['label' => 'Administrator'])->id, 'is_active' => true]);
    }

    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    public function test_the_recommended_worker_section_has_one_row_per_recommended_worker(int $recommended): void
    {
        $token = $this->demandToken(['recommended_workers' => $recommended, 'is_draft' => true]);
        $section = $this->requirement('Recommended worker');
        $slots = $recommended === 0 ? [] : range(1, $recommended);

        $rows = TokenChecklistService::rows($token);

        $workerRows = $rows->where('requirement.id', $section->id)->values();
        $this->assertCount(10 + $recommended, $rows);
        $this->assertSame(array_map(fn (int $slot): string => $section->id.'-'.$slot, $slots), $workerRows->pluck('key')->all());
        $this->assertSame(array_map(fn (int $slot): string => 'Recommended Worker '.$slot, $slots), $workerRows->pluck('label')->all());
        $this->assertTrue($workerRows->every(fn (array $row): bool => $row['applies'] && $row['open'] && $row['checkpoints']->count() === 5));
        $missing = TokenChecklistService::missingForSubmission($token);
        foreach ($slots as $slot) {
            $this->assertSame('Upload the Recommended Worker '.$slot.' document.', $missing['documents.'.$section->id.'-'.$slot]);
        }
        $this->assertSame('Upload the Additional supporting documents document or explain why it is not available.', $missing['documents.'.$this->requirement('Additional supporting documents')->id]);
    }

    public function test_a_recommended_worker_dropped_from_the_token_keeps_its_files_listed_but_takes_no_new_ones(): void
    {
        $token = $this->demandToken(['recommended_workers' => 2, 'is_draft' => true]);
        $key = $this->requirement('Recommended worker')->id.'-2';
        $this->saveDocuments($token, files: ['documents' => [$key => $this->pdf('second-worker.pdf')]]);
        $token->update(['recommended_workers' => 1]);

        $this->saveDocuments($token->fresh(), files: ['documents' => [$key => $this->pdf('ignored.pdf')]]);

        $this->assertDatabaseMissing('documents', ['original_name' => 'ignored.pdf']);
        $row = TokenChecklistService::rows($token->fresh())->firstWhere('key', $key);
        $this->assertFalse($row['applies']);
        $this->assertSame(['second-worker.pdf'], $row['item']->documents->pluck('original_name')->all());
        $this->assertSame(2, $row['item']->recommended_worker);
        $missing = TokenChecklistService::missingForSubmission($token->fresh());
        $this->assertArrayHasKey('documents.'.$this->requirement('Recommended worker')->id.'-1', $missing);
        $this->assertArrayNotHasKey('documents.'.$key, $missing);
    }

    public function test_submitting_opens_a_review_row_for_each_recommended_worker(): void
    {
        $token = $this->demandToken(['recommended_workers' => 2]);

        TokenChecklistService::syncItems($token);

        $this->assertSame([1, 2], $token->checklistItems()->where('document_requirement_id', $this->requirement('Recommended worker')->id)->orderBy('recommended_worker')->pluck('recommended_worker')->all());
        $this->assertSame(11 + 1, $token->checklistItems()->count());
    }

    /** @return array<string, array{list<string>, DocumentReviewStatus}> */
    public static function checkpointOutcomes(): array
    {
        return [
            'any missing' => [['missing', 'invalid', 'verified'], DocumentReviewStatus::Missing],
            'any invalid' => [['invalid', 'pending', 'verified'], DocumentReviewStatus::Invalid],
            'any pending' => [['pending', 'verified', 'verified'], DocumentReviewStatus::Pending],
            'all not applicable' => [['not-applicable', 'not-applicable', 'not-applicable'], DocumentReviewStatus::NotApplicable],
            'verified and not applicable' => [['verified', 'not-applicable', 'verified'], DocumentReviewStatus::Verified],
        ];
    }

    /** @param list<string> $statuses */
    #[DataProvider('checkpointOutcomes')]
    public function test_a_section_with_checkpoints_takes_its_status_from_its_checkpoints(array $statuses, DocumentReviewStatus $expected): void
    {
        $token = $this->demandToken();
        $section = $this->requirement('Demand letters and authorization');
        $checks = [];
        foreach ($section->checkpoints as $index => $checkpoint) {
            $checks[$checkpoint->id] = ['status' => $statuses[$index], 'remark' => 'Remark for the agency '.$index];
        }

        TokenChecklistService::saveReview($token, [
            'items' => [$section->id => ['status' => 'verified', 'remark' => 'Section remark', 'checks' => $checks]],
            'payment_status' => 'pending',
        ], $this->admin);

        $item = $token->checklistItems()->with('checkpointReviews')->sole();
        $this->assertSame($expected, $item->status);
        $this->assertSame('Section remark', $item->remark);
        $this->assertSame($statuses, $item->checkpointReviews->sortBy('id')->map(fn ($review): string => $review->status->value)->values()->all());
        $this->assertTrue($item->checkpointReviews->every(fn ($review): bool => $review->reviewed_by === $this->admin->id && $review->reviewed_at !== null));
        $audit = AuditLog::where('action', 'review-documents')->sole();
        $this->assertSame($statuses, array_values($audit->new_values['checkpoints'][$section->id]));
        $this->assertSame($expected->value, $audit->new_values['documents'][$section->id]);
        $this->assertStringNotContainsString('Remark for the agency', json_encode([$audit->old_values, $audit->new_values]));
    }

    public function test_replacing_a_returned_section_reopens_only_the_checkpoints_marked_for_correction(): void
    {
        $section = $this->requirement('Demand letters and authorization');
        $token = $this->submittedWith([$section->id => $this->pdf('letters.pdf')]);
        [$agencyLetter, $companyLetter, $authorization] = $section->checkpoints->all();
        $this->review($token, [$section->id => [$agencyLetter->id => 'verified', $companyLetter->id => 'missing', $authorization->id => 'invalid']]);
        $this->returnToAgency($token);
        $this->assertSame(DocumentReviewStatus::Missing, $this->item($token, $section)->status);
        $this->assertTrue(TokenChecklistService::rows($token->fresh())->firstWhere('key', (string) $section->id)['open']);

        $this->saveDocuments($token->fresh(), files: ['documents' => [$section->id => $this->pdf('letters-corrected.pdf')]]);

        $row = TokenChecklistService::rows($token->fresh())->firstWhere('key', (string) $section->id);
        $this->assertSame(DocumentReviewStatus::Pending, $row['item']->status);
        $this->assertSame([DocumentReviewStatus::Verified, DocumentReviewStatus::Pending, DocumentReviewStatus::Pending], $row['checkpoints']->pluck('status')->all());
        $this->assertSame(['letters-corrected.pdf'], $row['item']->documents->pluck('original_name')->all());
        $this->assertArrayNotHasKey('documents.'.$section->id, TokenChecklistService::missingForSubmission($token->fresh()));
    }

    public function test_a_section_that_allows_an_explanation_can_be_submitted_without_its_file(): void
    {
        $token = $this->demandToken(['is_draft' => true]);
        $projects = $this->requirement('Company projects');
        $contract = $this->requirement('Employment contract');
        $this->assertSame('Upload the Company projects document or explain why it is not available.', TokenChecklistService::missingForSubmission($token)['documents.'.$projects->id]);

        $this->saveDocuments($token, ['exception_reasons' => [$projects->id => '  The company was registered this year.  ', $contract->id => 'Not ready yet.']]);

        $missing = TokenChecklistService::missingForSubmission($token->fresh());
        $this->assertArrayNotHasKey('documents.'.$projects->id, $missing);
        $this->assertSame('Upload the Employment contract document.', $missing['documents.'.$contract->id]);
        $this->assertSame('The company was registered this year.', $this->item($token, $projects)->exception_reason);
        $this->assertTrue($this->item($token, $projects)->hasException());
        $this->assertNull($token->checklistItems()->where('document_requirement_id', $contract->id)->first()?->exception_reason);

        $this->saveDocuments($token->fresh(), ['exception_reasons' => [$projects->id => 'The company was registered this year.']], ['documents' => [$projects->id => $this->pdf('projects.pdf')]]);

        $item = $this->item($token, $projects);
        $this->assertNull($item->exception_reason);
        $this->assertSame(['projects.pdf'], $item->documents->pluck('original_name')->all());
    }

    public function test_explaining_a_returned_section_counts_as_its_correction(): void
    {
        $projects = $this->requirement('Company projects');
        $token = $this->submittedWith([$projects->id => $this->pdf('projects.pdf')]);
        $this->review($token, [$projects->id => [$projects->checkpoints->sole()->id => 'invalid']]);
        $this->returnToAgency($token);
        $this->saveDocuments($token->fresh(), ['remove_documents' => [$this->item($token, $projects)->documents->sole()->id]]);

        $changes = $this->saveDocuments($token->fresh(), ['exception_reasons' => [$projects->id => 'The projects are confidential until handover.']]);

        $item = $this->item($token, $projects);
        $this->assertSame(DocumentReviewStatus::Pending, $item->status);
        $this->assertSame(DocumentReviewStatus::Pending, $item->checkpointReviews->sole()->status);
        $this->assertTrue($item->hasException());
        $this->assertArrayNotHasKey('documents.'.$projects->id, TokenChecklistService::missingForSubmission($token->fresh()));
        $this->assertSame([['label' => 'Company projects', 'name' => 'Explained why the document is not available', 'exception' => true]],
            array_map(fn (array $change): array => array_intersect_key($change, array_flip(['label', 'name', 'exception'])), $changes));
        $this->assertStringNotContainsString('confidential', json_encode(AuditLog::where('action', 'explain-missing-document')->sole()->new_values));
    }

    public function test_an_explanation_the_high_commission_accepted_is_closed_on_a_returned_token(): void
    {
        $projects = $this->requirement('Company projects');
        $token = $this->demandToken(['is_draft' => true]);
        $this->saveDocuments($token, ['exception_reasons' => [$projects->id => 'No projects yet.']]);
        $token->update(['is_draft' => false]);
        $this->review($token, [$projects->id => [$projects->checkpoints->sole()->id => 'not-applicable']]);
        $this->returnToAgency($token);

        $this->assertFalse(TokenChecklistService::rows($token->fresh())->firstWhere('key', (string) $projects->id)['open']);
        $this->expectException(ValidationException::class);

        $this->saveDocuments($token->fresh(), ['exception_reasons' => [$projects->id => 'Changed explanation.']]);
    }

    public function test_reusable_documents_are_the_agencys_verified_documents_of_the_same_section_for_that_company(): void
    {
        $profile = $this->requirement('Company profile and registration');
        $earlier = $this->demandToken(['file_status' => 'approved']);
        $earlierFile = $this->section($earlier, $profile, 'earlier.pdf');
        $later = $this->demandToken();
        $this->section($later, $profile, 'later.pdf');
        $linking = $this->demandToken();
        $this->section($linking, $profile, null)->update(['attested_document_id' => $earlierFile->id]);
        $this->section($this->demandToken(), $profile, 'pending-review.pdf', DocumentReviewStatus::Pending);
        $this->section($this->demandToken(), $this->requirement('Job Centre approval'), 'other-section.pdf');
        $this->section($this->demandToken(['is_draft' => true]), $profile, 'draft.pdf');
        $this->section($this->demandToken(['file_status' => 'rejected']), $profile, 'rejected.pdf');
        $this->section($this->demandToken(['file_status' => 'cancelled', 'cancelled_at' => now()]), $profile, 'cancelled.pdf');
        $this->section($this->demandToken(['agency_id' => Agency::create(['name' => 'Other Agency'])->id]), $profile, 'other-agency.pdf');
        $this->section($this->demandToken(['company_id' => Company::create(['name' => 'Other Company'])->id]), $profile, 'other-company.pdf');
        $current = $this->demandToken();
        $this->section($current, $profile, 'current.pdf');

        $documents = TokenChecklistService::reusableDocuments($this->portal, $profile, $this->company->id, $current);

        $this->assertSame(['later.pdf', 'earlier.pdf'], $documents->pluck('original_name')->all());
        $this->assertSame($later->id, $documents->first()->token->id);
        $this->assertTrue(TokenChecklistService::reusableDocuments($this->portal, $profile, null)->isEmpty());
        $this->assertTrue(TokenChecklistService::reusableDocuments($this->portal, $this->requirement('Job Centre approval'), $this->company->id)->isEmpty());
    }

    public function test_a_new_token_reuses_a_verified_company_document_for_the_officer_to_check_again(): void
    {
        $profile = $this->requirement('Company profile and registration');
        $earlier = $this->demandToken(['file_status' => 'approved']);
        $verified = $this->section($earlier, $profile, 'profile.pdf');
        $token = $this->demandToken(['is_draft' => true]);

        $changes = $this->saveDocuments($token, ['reused_documents' => [$profile->id => $verified->id]]);

        $item = $this->item($token, $profile);
        $this->assertSame($verified->id, $item->attested_document_id);
        $this->assertSame(DocumentReviewStatus::Pending, $item->status);
        $this->assertArrayNotHasKey('documents.'.$profile->id, TokenChecklistService::missingForSubmission($token->fresh()));
        $this->assertSame('Reused verified document from '.$earlier->token_number, $changes[0]['name']);
        $this->assertTrue($changes[0]['reused']);
        $this->assertSame($earlier->id, $changes[0]['token_id']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'reuse-document', 'record_id' => (string) $item->id]);
    }

    public function test_a_document_reused_through_another_token_links_to_the_token_its_file_belongs_to(): void
    {
        $profile = $this->requirement('Company profile and registration');
        $original = $this->demandToken(['file_status' => 'approved']);
        $file = $this->section($original, $profile, 'profile.pdf');
        $original->checklistItems()->update(['status' => DocumentReviewStatus::Pending->value]);
        $reusing = $this->demandToken(['file_status' => 'approved']);
        $this->section($reusing, $profile, null)->update(['attested_document_id' => $file->id]);
        $token = $this->demandToken(['is_draft' => true]);

        $changes = $this->saveDocuments($token, ['reused_documents' => [$profile->id => $file->id]]);

        $this->assertSame('Reused verified document from '.$reusing->token_number, $changes[0]['name']);
        $this->assertSame($original->id, $changes[0]['token_id']);
    }

    public function test_an_attested_demand_letter_change_links_to_the_token_of_the_letter(): void
    {
        $visa = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA', 'is_active' => true]);
        $attested = DocumentRequirement::factory()->for($visa, 'category')->create(['name' => 'Attested demand letter', 'accepts_attested_demand_letter' => true]);
        $demand = $this->demandToken(['file_status' => 'approved']);
        $letter = $this->tokenDocument($demand, 'demand-letter.pdf');
        $token = $this->demandToken(['token_category_id' => $visa->id, 'is_draft' => true]);

        $changes = $this->saveDocuments($token, ['attested_documents' => [$attested->id => $letter->id]]);

        $this->assertSame('Attested demand letter '.$demand->token_number, $changes[0]['name']);
        $this->assertSame($demand->id, $changes[0]['token_id']);
        $this->assertSame($letter->id, $token->checklistItems()->sole()->attested_document_id);
    }

    public function test_reusable_documents_for_several_companies_keep_each_companys_scope_in_one_query(): void
    {
        $profile = $this->requirement('Company profile and registration');
        $second = Company::create(['name' => 'Second Company', 'is_active' => true]);
        $third = Company::create(['name' => 'Third Company', 'is_active' => true]);
        $this->section($this->demandToken(), $profile, 'first.pdf');
        $this->section($this->demandToken(['company_id' => $second->id]), $profile, 'second.pdf');
        $this->section($this->demandToken(['company_id' => $third->id]), $profile, 'third.pdf');
        $this->section($this->demandToken(['company_id' => $second->id, 'agency_id' => Agency::create(['name' => 'Other Agency'])->id]), $profile, 'other-agency.pdf');
        $this->section($this->demandToken(['company_id' => $second->id, 'file_status' => 'rejected']), $profile, 'rejected.pdf');
        $current = $this->demandToken(['company_id' => $second->id]);
        $this->section($current, $profile, 'current.pdf');

        $this->portal->isAgency();
        DB::enableQueryLog();
        TokenChecklistService::reusableDocuments($this->portal, $profile, $this->company->id, $current);
        $singleCompanyQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        $documents = TokenChecklistService::reusableDocuments($this->portal, $profile, [$this->company->id, $second->id], $current);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(['second.pdf', 'first.pdf'], $documents->pluck('original_name')->all());
        $this->assertSame([$second->id, $this->company->id], $documents->map(fn (Document $document): int => $document->token->company->id)->all());
        $this->assertSame($singleCompanyQueries, $queries);
        $this->assertTrue(TokenChecklistService::reusableDocuments($this->portal, $profile, [])->isEmpty());
    }

    public function test_a_document_outside_the_reusable_ones_cannot_be_linked(): void
    {
        $profile = $this->requirement('Company profile and registration');
        $otherAgency = $this->section($this->demandToken(['agency_id' => Agency::create(['name' => 'Other Agency'])->id]), $profile, 'other-agency.pdf');
        $token = $this->demandToken(['is_draft' => true]);

        try {
            $this->saveDocuments($token, ['reused_documents' => [$profile->id => $otherAgency->id]]);
            $this->fail('Linking another agency document was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(['reused_documents.'.$profile->id], array_keys($exception->errors()));
        }

        $this->assertNull($token->checklistItems()->where('document_requirement_id', $profile->id)->first()?->attested_document_id);
    }

    public function test_an_approved_demand_letter_submission_offers_its_demand_letter_section_when_it_has_no_demand_letter_upload(): void
    {
        $letters = $this->requirement('Demand letters and authorization');
        $sectionOnly = $this->demandToken(['file_status' => 'approved']);
        $this->section($sectionOnly, $letters, 'section-letters.pdf');
        $withUpload = $this->demandToken(['file_status' => 'approved']);
        $this->section($withUpload, $letters, 'section-of-uploaded.pdf');
        $this->tokenDocument($withUpload, 'demand-letter.pdf');
        $this->section($this->demandToken(), $letters, 'still-under-review.pdf');

        $documents = TokenChecklistService::attestedDemandLetters($this->portal, $this->company->id);

        $this->assertSame(['demand-letter.pdf', 'section-letters.pdf'], $documents->pluck('original_name')->all());
        $this->assertSame($sectionOnly->id, $documents->last()->token->id);
    }

    public function test_the_separate_demand_letter_upload_gives_way_to_an_active_demand_letter_section(): void
    {
        $this->assertTrue(TokenChecklistService::checklistHoldsDemandLetter($this->category));

        $this->requirement('Demand letters and authorization')->update(['is_active' => false]);

        $this->assertFalse(TokenChecklistService::checklistHoldsDemandLetter($this->category->fresh('documentRequirements')));
        $this->assertFalse(TokenChecklistService::checklistHoldsDemandLetter(null));
    }

    public function test_the_demand_letter_section_is_mandatory_even_when_configured_otherwise(): void
    {
        $letters = $this->requirement('Demand letters and authorization');
        $letters->update(['is_required' => false, 'allows_exception' => true]);
        $token = $this->demandToken(['is_draft' => true]);

        $this->saveDocuments($token, ['exception_reasons' => [$letters->id => 'The company will send it later.']]);

        $this->assertNull($token->checklistItems()->where('document_requirement_id', $letters->id)->first()?->exception_reason);
        $this->assertSame('Upload the Demand letters and authorization document.', TokenChecklistService::missingForSubmission($token->fresh())['documents.'.$letters->id]);
        $this->assertFalse(TokenChecklistService::acceptsException($letters));
        $this->assertTrue(TokenChecklistService::isRequired($letters));
    }

    public function test_an_explanation_stored_for_the_demand_letter_section_does_not_stand_in_for_it(): void
    {
        $letters = $this->requirement('Demand letters and authorization');
        $letters->update(['allows_exception' => true]);
        $token = $this->demandToken();
        $token->checklistItems()->create(['document_requirement_id' => $letters->id, 'status' => DocumentReviewStatus::Pending, 'exception_reason' => 'Stored before the rule.']);

        $this->assertSame('Upload the Demand letters and authorization document.', TokenChecklistService::missingForSubmission($token->fresh())['documents.'.$letters->id]);
        $this->assertContains('Demand letters and authorization', TokenChecklistService::unsettledForApproval($token->fresh()));
    }

    public function test_saving_a_review_that_only_changes_the_payment_records_no_checkpoint_checks(): void
    {
        $token = $this->submittedWith([]);
        $letters = $this->requirement('Demand letters and authorization');
        $untouched = TokenChecklistService::rows($token)->mapWithKeys(fn (array $row): array => [$row['key'] => [
            'remark' => '',
            'checks' => $row['checkpoints']->mapWithKeys(fn (array $check): array => [$check['checkpoint']->id => ['status' => 'pending', 'remark' => '']])->all(),
        ]])->all();

        TokenChecklistService::saveReview($token, ['items' => $untouched, 'payment_status' => 'verified'], $this->admin);

        $this->assertDatabaseCount('token_checklist_checkpoints', 0);
        $this->assertSame(['payment'], array_keys(AuditLog::where('action', 'review-documents')->sole()->new_values));

        $authorization = $letters->checkpoints->firstWhere('label', 'Authorization letter');
        $untouched[$letters->id]['checks'][$authorization->id]['status'] = 'verified';
        TokenChecklistService::saveReview(Token::findOrFail($token->id), ['items' => $untouched, 'payment_status' => 'verified'], $this->admin);

        $review = TokenChecklistCheckpoint::sole();
        $this->assertSame([$authorization->id, DocumentReviewStatus::Verified, $this->admin->id], [$review->document_checkpoint_id, $review->status, $review->reviewed_by]);
        $audit = AuditLog::where('action', 'review-documents')->latest('id')->first();
        $this->assertSame([$letters->id => [$authorization->id => 'verified']], $audit->new_values['checkpoints']);
    }

    public function test_approval_waits_for_each_recommended_worker_by_its_row_label(): void
    {
        $token = $this->demandToken(['recommended_workers' => 1]);
        TokenChecklistService::syncItems($token);
        $token->checklistItems()->where('recommended_worker', 0)->update(['status' => DocumentReviewStatus::Verified->value]);

        $this->assertSame(['Recommended Worker 1'], TokenChecklistService::unsettledForApproval($token->fresh()));
    }

    /** @param array<string, mixed> $attributes */
    private function demandToken(array $attributes = []): Token
    {
        return Token::create($attributes + [
            'token_number' => 'DLS-'.fake()->unique()->numerify('########'), 'token_category_id' => $this->category->id,
            'company_id' => $this->company->id, 'agency_id' => $this->agency->id, 'received_on' => today(),
            'demanded_workers' => 10, 'recommended_workers' => 0, 'submitted_via' => 'portal', 'file_status' => 'pending',
            'is_draft' => false, 'created_by' => $this->portal->id,
        ]);
    }

    /** A submitted token whose sections got these files while it was a draft. */
    private function submittedWith(array $files): Token
    {
        $token = $this->demandToken(['is_draft' => true]);
        $this->saveDocuments($token, files: ['documents' => $files]);
        $token->update(['is_draft' => false]);
        TokenChecklistService::syncItems($token);

        return Token::findOrFail($token->id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $files
     * @return list<array<string, mixed>>
     */
    private function saveDocuments(Token $token, array $input = [], array $files = []): array
    {
        $storedPaths = [];

        return TokenChecklistService::saveDocuments($token, Request::create('/portal/tokens', 'POST', $input, [], $files), $this->portal, $storedPaths);
    }

    /** @param array<int, array<int, string>> $checks Checkpoint statuses by requirement id and checkpoint id. */
    private function review(Token $token, array $checks): void
    {
        TokenChecklistService::saveReview(Token::withDrafts()->findOrFail($token->id), [
            'items' => array_map(fn (array $statuses): array => ['checks' => array_map(fn (string $status): array => ['status' => $status], $statuses)], $checks),
            'payment_status' => 'pending',
        ], $this->admin);
    }

    private function returnToAgency(Token $token): void
    {
        TokenFeedback::create(['token_id' => $token->id, 'round' => 1, 'message' => 'Please correct the documents.', 'created_by' => $this->admin->id]);
        $token->update(['file_status' => 'returned']);
    }

    /** A section of the token with the given status and, unless $fileName is null, one current file, which is returned. */
    private function section(Token $token, DocumentRequirement $requirement, ?string $fileName, DocumentReviewStatus $status = DocumentReviewStatus::Verified): Document|TokenChecklistItem
    {
        $item = $token->checklistItems()->create(['document_requirement_id' => $requirement->id, 'status' => $status]);
        if ($fileName === null) {
            return $item;
        }

        return Document::create([
            'token_id' => $token->id, 'token_checklist_item_id' => $item->id, 'type' => Document::CHECKLIST_TYPE, 'version' => 1,
            'original_name' => $fileName, 'path' => 'documents/tokens/'.$token->id.'/checklist/'.$fileName, 'mime_type' => 'application/pdf', 'size' => 20,
            'uploaded_by' => $this->portal->id,
        ]);
    }

    private function tokenDocument(Token $token, string $fileName): Document
    {
        return Document::create([
            'token_id' => $token->id, 'type' => 'demand-letter', 'collection_key' => fake()->uuid(), 'version' => 1,
            'original_name' => $fileName, 'path' => 'documents/tokens/'.$token->id.'/'.$fileName, 'mime_type' => 'application/pdf', 'size' => 20,
            'uploaded_by' => $this->portal->id,
        ]);
    }

    private function item(Token $token, DocumentRequirement $requirement): TokenChecklistItem
    {
        return TokenChecklistItem::with(['documents', 'checkpointReviews', 'requirement'])->where('token_id', $token->id)->where('document_requirement_id', $requirement->id)->sole();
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
