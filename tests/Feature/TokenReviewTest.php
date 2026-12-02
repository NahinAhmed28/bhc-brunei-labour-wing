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
use App\Models\TokenFeedback;
use App\Models\User;
use App\TokenActivityEvent;
use App\TokenSubmissionStatus;
use Database\Seeders\DocumentRequirementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TokenReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_panel_lists_every_required_document_with_its_files_for_administrators(): void
    {
        Storage::fake('local');
        [, $token, $category] = $this->submittedApplication();
        $visa = $token->documents()->where('original_name', 'visa-1.pdf')->sole();

        $response = $this->actingAs($this->staff('administrator'))->get(route('tokens.show', $token));

        $response->assertSee('action="'.route('tokens.review.update', $token).'"', false)
            ->assertSeeInOrder(['Application letters', 'BOESL confirmation', 'Visa and passport', 'LD and insurance', 'Attested demand letter', 'Payment receipt'])
            ->assertSee('href="'.route('documents.preview', $visa).'"', false)
            ->assertSee('name="items['.$this->requirement($category, 'Visa and passport')->id.'][original_status]"', false)
            ->assertDontSee('name="items['.$this->requirement($category, 'Application letters')->id.'][original_status]"', false)
            ->assertSee('name="payment_status"', false)
            ->assertSee('value="approve"', false);
        $this->actingAs($this->staff('viewer'))->get(route('tokens.show', $token))
            ->assertDontSee('action="'.route('tokens.review.update', $token).'"', false);
    }

    public function test_saving_the_review_records_each_check_and_keeps_remarks_out_of_the_audit_trail(): void
    {
        Storage::fake('local');
        [, $token, $category] = $this->submittedApplication();
        $admin = $this->staff('administrator');
        $letters = $this->requirement($category, 'Application letters');
        $visas = $this->requirement($category, 'Visa and passport');
        $review = $this->review($category, [
            $letters->id => ['status' => 'invalid', 'remark' => 'The letter is unsigned.'],
            $visas->id => ['status' => 'verified', 'original_status' => 'verified', 'original_remark' => 'Original visas seen.'],
        ]);

        $response = $this->actingAs($admin)->put(route('tokens.review.update', $token), [
            'payment_status' => 'verified', 'amount' => '120.50', 'receipt_number' => 'BIBD-778', 'payment_remark' => 'Transfer received.',
        ] + $review);

        $response->assertRedirect(route('tokens.show', $token).'#review')->assertSessionHas('success', 'Review saved.');
        $items = $token->checklistItems()->get()->keyBy('document_requirement_id');
        $this->assertSame(DocumentReviewStatus::Invalid, $items[$letters->id]->status);
        $this->assertSame('The letter is unsigned.', $items[$letters->id]->remark);
        $this->assertSame($admin->id, $items[$letters->id]->reviewed_by);
        $this->assertSame(DocumentReviewStatus::Verified, $items[$visas->id]->original_status);
        $this->assertSame('Original visas seen.', $items[$visas->id]->original_remark);
        $this->assertSame($admin->id, $items[$visas->id]->original_verified_by);
        $this->assertDatabaseHas('tokens', ['id' => $token->id, 'payment_status' => 'verified', 'amount' => 120.5, 'receipt_number' => 'BIBD-778', 'payment_remark' => 'Transfer received.', 'payment_verified_by' => $admin->id]);
        $this->assertSame('pending', $token->fresh()->file_status);
        $audit = AuditLog::where('action', 'review-documents')->sole();
        $this->assertSame('invalid', $audit->new_values['documents'][$letters->id]);
        $this->assertSame('verified', $audit->new_values['payment']);
        $this->assertStringNotContainsString('unsigned', json_encode($audit->new_values));
    }

    public function test_approval_waits_until_every_required_document_is_verified_or_not_applicable(): void
    {
        Storage::fake('local');
        [, $token, $category] = $this->submittedApplication();
        $review = $this->review($category, [
            $this->requirement($category, 'BOESL confirmation')->id => ['status' => 'missing'],
            $this->requirement($category, 'Payment receipt')->id => ['status' => 'pending'],
        ], 'verified');

        $response = $this->actingAs($this->staff('administrator'))->put(route('tokens.review.update', $token), ['decision' => 'approve'] + $review);

        $response->assertSessionHasErrors(['decision' => 'Verify each required document, or mark it not applicable, before approving: BOESL confirmation, Payment receipt.']);
        $this->assertSame('pending', $token->fresh()->file_status);
        $this->assertSame(0, $token->checklistItems()->where('status', 'verified')->count());
    }

    public function test_a_document_without_checkpoints_still_needs_its_check(): void
    {
        Storage::fake('local');
        [, $token, $category] = $this->submittedApplication();
        $letters = $this->requirement($category, 'Application letters');
        $review = $this->review($category);
        unset($review['items'][$letters->id]['status']);

        $this->actingAs($this->staff('administrator'))->put(route('tokens.review.update', $token), $review)
            ->assertSessionHasErrors(['items.'.$letters->id.'.status' => 'The document check field is required.']);

        $this->assertDatabaseMissing('audit_logs', ['action' => 'review-documents']);
    }

    public function test_approving_a_verified_application_accepts_and_locks_it(): void
    {
        Storage::fake('local');
        [$portal, $token, $category] = $this->submittedApplication();
        $admin = $this->staff('super-admin');
        $review = $this->review($category, [$this->requirement($category, 'Attested demand letter')->id => ['status' => 'not-applicable']], 'verified');

        $this->actingAs($admin)->put(route('tokens.review.update', $token), ['decision' => 'approve', 'decision_note' => 'All documents in order.'] + $review)
            ->assertSessionHas('success', 'Application approved. The agency can no longer change it.');

        $token->refresh();
        $this->assertSame('approved', $token->file_status);
        $this->assertNotNull($token->accepted_at);
        $this->assertSame(TokenSubmissionStatus::Approved, $token->submissionStatus());
        $this->assertDatabaseHas('token_activities', ['token_id' => $token->id, 'event' => TokenActivityEvent::Approved->value, 'actor_id' => $admin->id, 'note' => 'All documents in order.']);
        $this->assertDatabaseHas('token_status_histories', ['token_id' => $token->id, 'field' => 'file_status', 'new_value' => 'approved']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'approve-token', 'record_id' => (string) $token->id]);
        $this->assertFalse(Gate::forUser($portal)->allows('update', $token));
    }

    public function test_a_category_without_a_checklist_can_be_approved_directly(): void
    {
        $token = $this->token(TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]));

        $this->actingAs($this->staff('administrator'))->put(route('tokens.review.update', $token), ['decision' => 'approve', 'payment_status' => 'not-applicable'])
            ->assertSessionHasNoErrors();

        $this->assertSame('approved', $token->fresh()->file_status);
    }

    public function test_returning_needs_feedback_and_reopens_the_token_for_the_agency(): void
    {
        Storage::fake('local');
        [$portal, $token, $category] = $this->submittedApplication();
        $admin = $this->staff('administrator');
        $review = $this->review($category, [$this->requirement($category, 'Application letters')->id => ['status' => 'invalid', 'remark' => 'Unsigned.']], 'verified');

        $this->actingAs($admin)->put(route('tokens.review.update', $token), ['decision' => 'return'] + $review)
            ->assertSessionHasErrors(['decision_note' => 'Write the feedback the agency will see when the token is returned.']);
        $this->assertDatabaseCount('token_feedback', 0);

        $this->put(route('tokens.review.update', $token), ['decision' => 'return', 'decision_note' => 'Replace the unsigned application letter.'] + $review)
            ->assertSessionHasNoErrors();

        $token->refresh();
        $this->assertSame('returned', $token->file_status);
        $this->assertSame(TokenSubmissionStatus::ReturnedForCorrection, $token->submissionStatus());
        $this->assertSame('Replace the unsigned application letter.', TokenFeedback::sole()->message);
        $this->assertTrue(Gate::forUser($portal)->allows('update', $token));
    }

    public function test_rejecting_needs_a_reason_that_the_agency_then_sees_on_the_locked_token(): void
    {
        Storage::fake('local');
        [$portal, $token, $category] = $this->submittedApplication();
        $review = $this->review($category);

        $this->actingAs($this->staff('administrator'))->put(route('tokens.review.update', $token), ['decision' => 'reject'] + $review)
            ->assertSessionHasErrors(['decision_note' => 'Write why the application is rejected. The agency will see it.']);
        $this->put(route('tokens.review.update', $token), ['decision' => 'reject', 'decision_note' => 'The demand letter has expired.'] + $review)
            ->assertSessionHas('success', 'Application rejected.');

        $this->assertSame(TokenSubmissionStatus::Rejected, $token->fresh()->submissionStatus());
        $this->assertDatabaseHas('token_activities', ['token_id' => $token->id, 'event' => TokenActivityEvent::Rejected->value, 'note' => 'The demand letter has expired.']);
        $this->actingAs($portal)->get(route('portal.tokens.show', $token))
            ->assertSeeText('This application was rejected by the High Commission.')
            ->assertSeeText('The demand letter has expired.')
            ->assertSeeText('Rejected by the High Commission');
        $this->put(route('portal.tokens.update', $token), ['required_visa_attestation' => 3])->assertForbidden();
    }

    public function test_a_decided_token_refuses_another_decision_but_still_records_checks(): void
    {
        Storage::fake('local');
        [, $token, $category] = $this->submittedApplication();
        $token->update(['file_status' => 'approved', 'accepted_at' => now()]);
        $visas = $this->requirement($category, 'Visa and passport');
        $review = $this->review($category, [$visas->id => ['status' => 'verified', 'original_status' => 'verified']]);

        $this->actingAs($this->staff('administrator'))->put(route('tokens.review.update', $token), ['decision' => 'reject', 'decision_note' => 'Too late.'] + $review)
            ->assertSessionHasErrors(['decision' => 'This token already has a final decision.']);
        $this->put(route('tokens.review.update', $token), $review)->assertSessionHasNoErrors();

        $this->assertSame('approved', $token->fresh()->file_status);
        $this->assertSame(DocumentReviewStatus::Verified, $token->checklistItems()->where('document_requirement_id', $visas->id)->sole()->original_status);
    }

    #[TestWith(['data-entry'])]
    #[TestWith(['viewer'])]
    #[TestWith(['agency'])]
    public function test_only_administrators_can_review(string $role): void
    {
        $token = $this->token(TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]));

        $this->actingAs($this->staff($role, $role === 'agency' ? ['agency_id' => $token->agency_id] : []))
            ->put(route('tokens.review.update', $token), ['decision' => 'approve', 'payment_status' => 'verified'])
            ->assertForbidden();

        $this->assertSame('pending', $token->fresh()->file_status);
    }

    /** @return array{User, Token, TokenCategory} */
    private function submittedApplication(): array
    {
        $company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $agency = Agency::create(['name' => 'Dhaka Agency', 'is_active' => true]);
        $category = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA', 'is_active' => true]);
        (new DocumentRequirementSeeder)->run();
        $category->load('documentRequirements');
        $portal = $this->staff('agency', ['agency_id' => $agency->id]);
        $attested = $this->requirement($category, 'Attested demand letter');

        $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'required_visa_attestation' => 3,
            'documents' => [
                $this->requirement($category, 'Application letters')->id => $this->pdf('application.pdf'),
                $this->requirement($category, 'BOESL confirmation')->id => $this->pdf('boesl-confirmation.pdf'),
                $this->requirement($category, 'Visa and passport')->id => [$this->pdf('visa-1.pdf')],
                $this->requirement($category, 'LD and insurance')->id => [$this->pdf('ld-insurance.pdf')],
                $attested->id => $this->pdf('attested-demand-copy.pdf'),
                $this->requirement($category, 'Payment receipt')->id => $this->pdf('receipt.pdf'),
            ],
            'attested_source' => [$attested->id => 'upload'],
        ])->assertSessionHasNoErrors();

        return [$portal, Token::sole(), $category];
    }

    /**
     * Review form input that saves only: every always-required document gets $status unless $overrides says otherwise.
     * Callers put their own decision or payment values first, so they win the array union.
     *
     * @param  array<int, array<string, string>>  $overrides
     * @return array<string, mixed>
     */
    private function review(TokenCategory $category, array $overrides = [], string $status = 'pending'): array
    {
        $items = [];
        foreach ($category->documentRequirements->whereNull('required_above_workers') as $requirement) {
            $items[$requirement->id] = ($overrides[$requirement->id] ?? []) + ['status' => $status];
        }

        return ['decision' => 'save', 'items' => $items, 'payment_status' => 'pending'];
    }

    private function token(TokenCategory $category): Token
    {
        return Token::create([
            'token_number' => 'DLS-'.fake()->unique()->numerify('########'), 'token_category_id' => $category->id,
            'company_id' => Company::create(['name' => 'Review Company'])->id, 'agency_id' => Agency::create(['name' => 'Review Agency'])->id,
            'received_on' => today(), 'demanded_workers' => 4, 'created_by' => User::factory()->create()->id,
            'file_status' => 'pending', 'boesl_status' => 'pending', 'submitted_via' => 'portal',
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function staff(string $role, array $attributes = []): User
    {
        return User::factory()->create($attributes + ['role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true]);
    }

    private function requirement(TokenCategory $category, string $name): DocumentRequirement
    {
        return $category->documentRequirements->firstWhere('name', $name);
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 20, 'application/pdf');
    }
}
