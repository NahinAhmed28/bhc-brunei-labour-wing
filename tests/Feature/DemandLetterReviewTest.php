<?php

namespace Tests\Feature;

use App\DocumentReviewStatus;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\DocumentRequirement;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\TokenChecklistItem;
use App\Models\User;
use App\Services\TokenChecklistService;
use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DemandLetterReviewTest extends TestCase
{
    use RefreshDatabase;

    private TokenCategory $category;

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
        $this->company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $this->portal = User::factory()->create([
            'role_id' => Role::where('name', 'agency')->sole()->id, 'is_active' => true,
            'agency_id' => Agency::create(['name' => 'Dhaka Agency', 'is_active' => true])->id,
        ]);
        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'administrator'], ['label' => 'Administrator'])->id, 'is_active' => true]);
    }

    public function test_the_review_panel_has_a_check_per_checkpoint_and_one_row_per_recommended_worker(): void
    {
        $token = $this->submittedToken(recommendedWorkers: 2);
        $letters = $this->requirement('Demand letters and authorization');
        $worker = $this->requirement('Recommended worker');
        $authorization = $letters->checkpoints->firstWhere('label', 'Authorization letter');

        $response = $this->actingAs($this->admin)->get(route('tokens.show', $token));

        $response->assertOk()
            ->assertSeeInOrder(['Demand letters and authorization', 'Agency demand letter (with contact number and email)', 'Authorization letter', 'Employment contract'])
            ->assertSeeInOrder(['Recommended Worker 1', 'Recommended Worker 2'])
            ->assertSee('name="items['.$letters->id.'][checks]['.$authorization->id.'][status]"', false)
            ->assertSee('name="items['.$letters->id.'][checks]['.$authorization->id.'][remark]"', false)
            ->assertSee('name="items['.$worker->id.'-2][checks]['.$worker->checkpoints->first()->id.'][status]"', false)
            ->assertDontSee('name="items['.$letters->id.'][status]"', false)
            ->assertSee('name="items['.$letters->id.'][remark]"', false)
            ->assertSeeText('Recommended Workers');
    }

    public function test_officers_verify_checkpoints_one_by_one_and_the_section_follows_them(): void
    {
        $token = $this->submittedToken();
        $letters = $this->requirement('Demand letters and authorization');
        [$agencyLetter, $companyLetter, $authorization] = $letters->checkpoints->all();

        $this->actingAs($this->admin)->put(route('tokens.review.update', $token), $this->review([
            $letters->id => ['checks' => [
                $agencyLetter->id => ['status' => 'verified'],
                $companyLetter->id => ['status' => 'verified'],
                $authorization->id => ['status' => 'pending'],
            ]],
        ]))->assertSessionHasNoErrors();

        $item = $this->item($token, $letters);
        $this->assertSame(DocumentReviewStatus::Pending, $item->status);
        $this->assertSame(['verified', 'verified', 'pending'], $this->checkpointStatuses($item, $letters));
        $this->assertSame($this->admin->id, $item->checkpointReviews->firstWhere('document_checkpoint_id', $agencyLetter->id)->reviewed_by);
        $this->assertNull($item->checkpointReviews->firstWhere('document_checkpoint_id', $authorization->id), 'A checkpoint left pending without a remark gets no review row.');

        $this->put(route('tokens.review.update', $token), $this->review([
            $letters->id => ['checks' => [$authorization->id => ['status' => 'verified']]],
        ]))->assertSessionHasNoErrors();

        $item = $this->item($token, $letters);
        $this->assertSame(DocumentReviewStatus::Verified, $item->status);
        $this->assertSame(['verified', 'verified', 'verified'], $this->checkpointStatuses($item, $letters));
    }

    public function test_one_invalid_checkpoint_makes_the_section_invalid_and_returning_reopens_only_that_section(): void
    {
        $token = $this->submittedToken();
        $contract = $this->requirement('Employment contract');
        $checks = $this->allChecks($token, 'verified');
        $checks[$contract->id]['checks'][$contract->checkpoints->sole()->id] = ['status' => 'invalid', 'remark' => 'The company seal is missing.'];

        $this->actingAs($this->admin)->put(route('tokens.review.update', $token), [
            'decision' => 'return', 'decision_note' => 'Send the sealed contract.',
        ] + $this->review($checks))->assertSessionHasNoErrors();

        $this->assertSame(DocumentReviewStatus::Invalid, $this->item($token, $contract)->status);
        $this->assertSame('returned', $token->fresh()->file_status);
        $open = TokenChecklistService::rows(Token::findOrFail($token->id))->where('open', true)->pluck('key')->all();
        $this->assertSame([(string) $contract->id], $open);
        $audit = AuditLog::where('action', 'review-documents')->sole();
        $this->assertSame('invalid', $audit->new_values['checkpoints'][$contract->id][$contract->checkpoints->sole()->id]);
        $this->assertSame('invalid', $audit->new_values['documents'][$contract->id]);
        $this->assertStringNotContainsString('seal is missing', json_encode([$audit->old_values, $audit->new_values]));
    }

    public function test_approval_waits_for_every_required_section_including_each_recommended_worker(): void
    {
        $token = $this->submittedToken(recommendedWorkers: 1);
        $workerKey = $this->requirement('Recommended worker')->id.'-1';
        $checks = $this->allChecks($token, 'verified');
        $workerChecks = $checks[$workerKey];
        $checks[$workerKey]['checks'] = array_map(fn (array $check): array => ['status' => 'pending'], $workerChecks['checks']);
        unset($checks[$this->requirement('Additional supporting documents')->id]);

        $this->actingAs($this->admin)->put(route('tokens.review.update', $token), ['decision' => 'approve'] + $this->review($checks))
            ->assertSessionHasErrors(['decision' => 'Verify each required document, or mark it not applicable, before approving: Recommended Worker 1.']);
        $this->assertSame('pending', $token->fresh()->file_status);

        $checks[$workerKey] = $workerChecks;
        $this->put(route('tokens.review.update', $token), ['decision' => 'approve'] + $this->review($checks))->assertSessionHasNoErrors();

        $this->assertSame('approved', $token->fresh()->file_status);
    }

    public function test_a_checkpoint_check_must_be_a_review_status(): void
    {
        $token = $this->submittedToken();
        $letters = $this->requirement('Demand letters and authorization');
        $field = 'items.'.$letters->id.'.checks.'.$letters->checkpoints->first()->id.'.status';

        $this->actingAs($this->admin)->put(route('tokens.review.update', $token), $this->review([
            $letters->id => ['checks' => [$letters->checkpoints->first()->id => ['status' => 'approved']]],
        ]))->assertSessionHasErrors([$field => 'The selected checkpoint check is invalid.']);

        $this->assertDatabaseCount('token_checklist_checkpoints', 0);
    }

    public function test_the_review_panel_shows_the_agencys_explanation_and_the_reused_document(): void
    {
        $profile = $this->requirement('Company profile and registration');
        $earlier = $this->submittedToken();
        $earlierItem = $this->item($earlier, $profile);
        $earlierItem->update(['status' => DocumentReviewStatus::Verified]);
        $reusedFile = $earlierItem->documents->sole();
        $existingWorkers = $this->requirement('Existing workers and labour licence');

        $token = $this->submittedToken(except: [$profile->id, $existingWorkers->id], input: [
            'reused_documents' => [$profile->id => $reusedFile->id],
            'exception_reasons' => [$existingWorkers->id => 'The company has no Bangladeshi workers yet.'],
        ]);

        $this->actingAs($this->admin)->get(route('tokens.show', $token))
            ->assertSeeText('Reused verified document from')
            ->assertSee('href="'.route('documents.preview', $reusedFile).'"', false)
            ->assertSeeText('The agency explained why the document is not available')
            ->assertSeeText('The company has no Bangladeshi workers yet.');
        $this->assertSame($reusedFile->id, $this->item($token, $profile)->attested_document_id);
    }

    /**
     * A submitted DLS token whose applicable sections each got a file while it was a draft, except the
     * sections in $except, which get only the extra $input instead.
     *
     * @param  list<int>  $except
     * @param  array<string, mixed>  $input
     */
    private function submittedToken(int $recommendedWorkers = 0, array $except = [], array $input = []): Token
    {
        $token = Token::create([
            'token_number' => 'DLS-'.fake()->unique()->numerify('########'), 'token_category_id' => $this->category->id,
            'company_id' => $this->company->id, 'agency_id' => $this->portal->agency_id, 'received_on' => today(),
            'demanded_workers' => 10, 'recommended_workers' => $recommendedWorkers, 'pre_selected' => $recommendedWorkers > 0,
            'submitted_via' => 'portal', 'file_status' => 'pending', 'boesl_status' => 'pending', 'is_draft' => true, 'created_by' => $this->portal->id,
        ]);
        $files = [];
        foreach (TokenChecklistService::rows($token) as ['key' => $key, 'requirement' => $requirement]) {
            if (! in_array($requirement->id, $except, true)) {
                $files[$key] = UploadedFile::fake()->create('section-'.$key.'.pdf', 20, 'application/pdf');
            }
        }
        $storedPaths = [];
        TokenChecklistService::saveDocuments($token, Request::create('/portal/tokens', 'POST', $input, [], ['documents' => $files]), $this->portal, $storedPaths);
        $token->update(['is_draft' => false]);
        TokenChecklistService::syncItems($token);

        return Token::findOrFail($token->id);
    }

    /**
     * Every row's checkpoints set to $status, keyed by row key.
     *
     * @return array<string, array{checks: array<int, array{status: string}>}>
     */
    private function allChecks(Token $token, string $status): array
    {
        return TokenChecklistService::rows($token)->mapWithKeys(fn (array $row): array => [$row['key'] => [
            'checks' => $row['checkpoints']->mapWithKeys(fn (array $checkpoint): array => [$checkpoint['checkpoint']->id => ['status' => $status]])->all(),
        ]])->all();
    }

    /**
     * Review form input that only saves.
     *
     * @param  array<int|string, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function review(array $items): array
    {
        return ['decision' => 'save', 'items' => $items, 'payment_status' => 'verified'];
    }

    /** @return list<string> */
    private function checkpointStatuses(TokenChecklistItem $item, DocumentRequirement $requirement): array
    {
        return $requirement->checkpoints->map(fn ($checkpoint): string => $item->checkpointReviews->firstWhere('document_checkpoint_id', $checkpoint->id)?->status->value ?? 'pending')->all();
    }

    private function item(Token $token, DocumentRequirement $requirement): TokenChecklistItem
    {
        return TokenChecklistItem::with(['documents', 'checkpointReviews'])->where('token_id', $token->id)
            ->where('document_requirement_id', $requirement->id)->where('recommended_worker', 0)->sole();
    }

    private function requirement(string $name): DocumentRequirement
    {
        return $this->category->documentRequirements->firstWhere('name', $name);
    }
}
