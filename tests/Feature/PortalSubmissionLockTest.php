<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Document;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\TokenFeedback;
use App\Models\User;
use App\TokenActivityEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PortalSubmissionLockTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIRMATION = 'Your application has been submitted successfully. Please download the PDF and visit the Bangladesh High Commission if required.';

    public function test_submission_opens_a_confirmation_modal_with_pdf_download_and_close_once(): void
    {
        [$portal, $company, , $category] = $this->dependencies();

        $response = $this->actingAs($portal)->followingRedirects()->post(route('portal.tokens.store'), $this->payload($company, $category));

        $token = Token::sole();
        $response->assertSeeText('Token submitted.')->assertSeeInOrder([
            'id="portalSubmissionCreatedModal"',
            self::CONFIRMATION,
            'data-bs-dismiss="modal">Close</button>',
            'href="'.route('portal.tokens.pdf', [$token, 'download' => 1]).'"',
            'Download PDF</a>',
        ], false);
        $this->get(route('portal.tokens.show', $token))->assertDontSee('id="portalSubmissionCreatedModal"', false);
    }

    public function test_confirmation_modal_does_not_appear_on_another_tokens_page(): void
    {
        [$portal, $company, $agency, $category] = $this->dependencies();
        $earlierToken = $this->token($portal, $company, $agency, $category);
        $this->actingAs($portal)->post(route('portal.tokens.store'), $this->payload($company, $category))->assertRedirect();

        $response = $this->get(route('portal.tokens.show', $earlierToken));

        $response->assertDontSee('id="portalSubmissionCreatedModal"', false);
    }

    /** @return array<string, array{list<array<string, string>>, bool}> */
    public static function feedbackRounds(): array
    {
        return [
            'never sent back' => [[], false],
            'sent back' => [[[]], true],
            'resubmitted after feedback' => [[['resubmitted_at' => '2026-11-27 09:00:00']], false],
            'feedback resolved without resubmission' => [[['resolved_at' => '2026-11-27 09:00:00']], false],
            'sent back again after an earlier round' => [[['resubmitted_at' => '2026-11-26 09:00:00', 'resolved_at' => '2026-11-26 10:00:00'], []], true],
        ];
    }

    /** @param list<array<string, string>> $rounds */
    #[DataProvider('feedbackRounds')]
    public function test_portal_changes_are_allowed_only_while_the_token_is_sent_back(array $rounds, bool $canChange): void
    {
        [$portal, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $reviewer = $this->user('super-admin');
        foreach ($rounds as $index => $attributes) {
            TokenFeedback::create($attributes + ['token_id' => $token->id, 'round' => $index + 1, 'message' => 'Round '.($index + 1), 'created_by' => $reviewer->id]);
        }

        $gate = Gate::forUser($portal);

        $this->assertSame($canChange, $gate->allows('update', $token));
        $this->assertSame($canChange, $gate->allows('uploadDocuments', $token));
    }

    public function test_token_under_review_refuses_every_portal_change(): void
    {
        Storage::fake('local');
        [$portal, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $document = $this->demandLetter($token, $portal);
        $this->actingAs($portal);

        $this->get(route('portal.tokens.edit', $token))->assertForbidden();
        $this->put(route('portal.tokens.update', $token), $this->payload($company, $category, 25) + ['portal_notes' => 'Changed under review'])->assertForbidden();
        $this->post(route('portal.tokens.documents.store', $token), ['type' => 'confirmation-letter', 'file' => UploadedFile::fake()->create('confirmation.pdf', 10, 'application/pdf')])->assertForbidden();
        $this->put(route('portal.tokens.documents.update', [$token, $document]), ['type' => 'demand-letter', 'file' => UploadedFile::fake()->create('corrected.pdf', 10, 'application/pdf'), 'portal_notes' => 'Changed under review'])->assertForbidden();

        $this->assertSame(10, $token->fresh()->demanded_workers);
        $this->assertNull($token->fresh()->portal_notes);
        $this->assertSame([$document->id], Document::pluck('id')->all());
        $this->assertSame([$document->path], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('token_activities', 0);
    }

    public function test_sent_back_token_accepts_portal_edits_and_records_the_note_change(): void
    {
        [$portal, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $this->sendBack($token);

        $response = $this->actingAs($portal)->put(route('portal.tokens.update', $token), $this->payload($company, $category, 15) + ['portal_notes' => 'Reduced the demand to 15 workers.']);

        $response->assertRedirect(route('portal.tokens.show', $token))->assertSessionHas('success', 'Demand information updated.');
        $this->assertDatabaseHas('tokens', ['id' => $token->id, 'demanded_workers' => 15, 'portal_notes' => 'Reduced the demand to 15 workers.']);
        $fields = $token->activities()->where('event', TokenActivityEvent::FieldsUpdated)->sole()->changes['fields'];
        $this->assertContains(['field' => 'portal_notes', 'label' => 'Note / Description', 'old' => null, 'new' => 'Reduced the demand to 15 workers.'], $fields);
    }

    public function test_resubmission_locks_the_token_again(): void
    {
        [$portal, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $this->sendBack($token);
        $this->actingAs($portal)->post(route('portal.tokens.resubmit', $token), ['note' => 'Updated as requested.'])->assertRedirect();

        $response = $this->put(route('portal.tokens.update', $token), $this->payload($company, $category, 20));

        $response->assertForbidden();
        $this->assertSame(10, $token->fresh()->demanded_workers);
    }

    public function test_token_page_under_review_offers_the_pdf_without_change_controls(): void
    {
        [$portal, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);

        $response = $this->actingAs($portal)->get(route('portal.tokens.show', $token));

        $response->assertSeeText('Your application is under review by the High Commission.')
            ->assertSee('href="'.route('portal.tokens.pdf', $token).'" target="_blank" rel="noopener"', false)
            ->assertSee('href="'.route('portal.tokens.pdf', [$token, 'download' => 1]).'"', false)
            ->assertDontSee('href="'.route('portal.tokens.edit', $token).'"', false)
            ->assertDontSee('action="'.route('portal.tokens.resubmit', $token).'"', false)
            ->assertDontSee('enctype="multipart/form-data"', false);
    }

    public function test_sent_back_token_page_explains_that_changes_are_open(): void
    {
        [$portal, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $this->sendBack($token);

        $response = $this->actingAs($portal)->get(route('portal.tokens.show', $token));

        $response->assertSeeText('The High Commission has sent this token back to you.')
            ->assertSee('href="'.route('portal.tokens.edit', $token).'"', false)
            ->assertSee('action="'.route('portal.tokens.documents.store', $token).'"', false);
    }

    #[TestWith([[], 'inline', 'view-pdf'])]
    #[TestWith([['download' => 1], 'attachment', 'download-pdf'])]
    public function test_portal_user_can_open_their_token_pdf_after_submitting(array $query, string $disposition, string $auditAction): void
    {
        [$portal, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category, ['token_number' => 'DLS-12345678']);

        $response = $this->actingAs($portal)->get(route('portal.tokens.pdf', ['token' => $token] + $query));

        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith($disposition.';', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString('DLS-12345678.pdf', (string) $response->headers->get('content-disposition'));
        $this->assertDatabaseHas('audit_logs', ['action' => $auditAction, 'module' => 'tokens', 'record_id' => (string) $token->id, 'user_id' => $portal->id]);
    }

    public function test_portal_pdf_of_another_agencys_token_is_not_found(): void
    {
        [$portal, $company, , $category] = $this->dependencies();
        $otherToken = $this->token($portal, $company, Agency::create(['name' => 'Other Agency', 'is_active' => true]), $category);

        $response = $this->actingAs($portal)->get(route('portal.tokens.pdf', $otherToken));

        $response->assertNotFound();
        $this->assertDatabaseCount('audit_logs', 0);
    }

    #[TestWith(['agency', false])]
    #[TestWith(['administrator', true])]
    public function test_token_pdf_prints_internal_remarks_only_for_staff(string $role, bool $printsRemarks): void
    {
        [$portal, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category, ['remarks' => 'Private staff remarks']);
        $this->actingAs($this->user($role));

        $pdfHtml = view('pdf.token', ['token' => $token->load(['company', 'agency', 'category', 'creator.role'])])->render();

        $this->assertSame($printsRemarks, str_contains($pdfHtml, 'Private staff remarks'));
    }

    /** @return array{User, Company, Agency, TokenCategory} */
    private function dependencies(): array
    {
        $company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $agency = Agency::create(['name' => 'Dhaka Agency', 'is_active' => true]);
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);

        return [$this->user('agency', ['agency_id' => $agency->id]), $company, $agency, $category];
    }

    /** @param array<string, mixed> $attributes */
    private function user(string $role, array $attributes = []): User
    {
        return User::factory()->create($attributes + ['role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true]);
    }

    /** @param array<string, mixed> $attributes */
    private function token(User $portal, Company $company, Agency $agency, TokenCategory $category, array $attributes = []): Token
    {
        return Token::create($attributes + [
            'token_number' => 'DLS-'.fake()->unique()->numerify('########'),
            'company_id' => $company->id, 'agency_id' => $agency->id, 'token_category_id' => $category->id,
            'received_on' => today(), 'demanded_workers' => 10, 'created_by' => $portal->id, 'submitted_via' => 'portal',
            'file_status' => 'pending', 'boesl_status' => 'pending',
        ]);
    }

    private function sendBack(Token $token): TokenFeedback
    {
        return TokenFeedback::create([
            'token_id' => $token->id, 'round' => 1, 'message' => 'Please correct the demanded workers.',
            'created_by' => $this->user('super-admin')->id,
        ]);
    }

    private function demandLetter(Token $token, User $uploader): Document
    {
        $path = 'documents/tokens/'.$token->id.'/original-demand.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 original');

        return Document::create([
            'token_id' => $token->id, 'type' => 'demand-letter', 'collection_key' => fake()->uuid(), 'version' => 1,
            'original_name' => 'original-demand.pdf', 'path' => $path, 'mime_type' => 'application/pdf', 'size' => 17,
            'uploaded_by' => $uploader->id,
        ]);
    }

    /** @return array<string, int> */
    private function payload(Company $company, TokenCategory $category, int $workers = 10): array
    {
        return ['company_id' => $company->id, 'token_category_id' => $category->id, 'demanded_workers' => $workers, 'recommended_workers' => 0];
    }
}
