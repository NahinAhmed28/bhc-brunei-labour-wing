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
use App\Models\User;
use App\Services\TokenChecklistService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SecureChecklistDocumentTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = '%PDF-1.4 private company registration';

    public function test_checklist_uploads_are_encrypted_and_authorized_downloads_return_the_original_pdf(): void
    {
        Storage::fake('local');
        [$portal, $requirement, $token] = $this->application();
        $paths = [];

        TokenChecklistService::saveDocuments($token, Request::create('/portal/tokens', 'POST', [], [], [
            'documents' => [$requirement->id => UploadedFile::fake()->createWithContent('registration.pdf', self::PDF)],
        ]), $portal, $paths);

        $document = $token->documents()->sole();
        Storage::disk('local')->assertExists($document->path);
        $this->assertStringNotContainsString(self::PDF, Storage::disk('local')->get($document->path));
        $this->assertSame(self::PDF, Crypt::decryptString(Storage::disk('local')->get($document->path)));
        $this->assertSame([$document->path], $paths);
        $this->actingAs($portal)->get(route('portal.tokens.documents.download', [$token->id, $document]))
            ->assertDownload('registration.pdf')->assertStreamedContent(self::PDF);
        $this->get(route('portal.tokens.documents.preview', [$token->id, $document]))
            ->assertHeader('Content-Type', 'application/pdf')->assertStreamedContent(self::PDF);
        $this->assertDatabaseHas('audit_logs', ['action' => 'preview-document', 'record_id' => (string) $document->id, 'user_id' => $portal->id]);
    }

    public function test_staff_preview_and_download_decrypt_checklist_files(): void
    {
        Storage::fake('local');
        [, $requirement, $token] = $this->application();
        $token->update(['is_draft' => false]);
        $document = $this->document($token, $requirement, encrypted: true);
        $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'administrator'], ['label' => 'Administrator'])->id]);

        $this->actingAs($admin)->get(route('documents.preview', $document))
            ->assertHeader('Content-Type', 'application/pdf')->assertStreamedContent(self::PDF);
        $this->get(route('documents.download', $document))
            ->assertDownload('registration.pdf')->assertStreamedContent(self::PDF);
    }

    public function test_legacy_plaintext_checklist_files_remain_readable(): void
    {
        Storage::fake('local');
        [$portal, $requirement, $token] = $this->application();
        $document = $this->document($token, $requirement);

        $this->actingAs($portal)->get(route('portal.tokens.documents.preview', [$token->id, $document]))
            ->assertStreamedContent(self::PDF);
    }

    public function test_tampered_encrypted_files_are_not_served_as_pdf_contents(): void
    {
        Storage::fake('local');
        [$portal, $requirement, $token] = $this->application();
        $document = $this->document($token, $requirement, encrypted: true);
        Storage::disk('local')->put($document->path, 'changed encrypted content');
        Exceptions::fake();

        $this->actingAs($portal)->get(route('portal.tokens.documents.preview', [$token->id, $document]))
            ->assertInternalServerError();

        Exceptions::assertReported(DecryptException::class);
    }

    public function test_verified_company_profiles_can_be_reused_between_categories_without_copying_the_version(): void
    {
        Storage::fake('local');
        [$portal, $requirement, $source] = $this->application();
        $source->update(['is_draft' => false, 'file_status' => 'approved']);
        $document = $this->document($source, $requirement);
        $targetRequirement = DocumentRequirement::factory()->create([
            'token_category_id' => TokenCategory::create(['name' => 'Worker Replacement', 'code' => 'WR', 'is_active' => true])->id,
            'name' => $requirement->name, 'reusable_for_company' => true,
        ]);
        $target = $this->token($portal, $targetRequirement, $source->company_id);
        $paths = [];

        TokenChecklistService::saveDocuments($target, Request::create('/portal/tokens', 'POST', [
            'reused_documents' => [$targetRequirement->id => $document->id],
            'reuse_confirmed' => [$targetRequirement->id => '1'],
        ]), $portal, $paths);

        $this->assertDatabaseHas('token_checklist_items', [
            'token_id' => $target->id, 'document_requirement_id' => $targetRequirement->id,
            'attested_document_id' => $document->id, 'status' => DocumentReviewStatus::Pending->value,
        ]);
        $this->assertDatabaseCount('documents', 1);
        $this->assertSame([], TokenChecklistService::missingForSubmission($target->fresh()));
        $this->assertDatabaseHas('audit_logs', ['action' => 'reuse-document']);
    }

    #[TestWith(['superseded'])]
    #[TestWith(['invalid'])]
    #[TestWith(['cancelled'])]
    #[TestWith(['agency'])]
    #[TestWith(['inactive'])]
    public function test_a_saved_reuse_choice_blocks_submission_after_its_source_stops_being_eligible(string $change): void
    {
        Storage::fake('local');
        [$portal, $requirement, $source] = $this->application();
        $source->update(['is_draft' => false, 'file_status' => 'approved']);
        $document = $this->document($source, $requirement);
        $target = $this->token($portal, $requirement, $source->company_id);
        $target->checklistItems()->create(['document_requirement_id' => $requirement->id, 'attested_document_id' => $document->id]);
        match ($change) {
            'superseded' => $document->update(['superseded_at' => now()]),
            'invalid' => $document->checklistItem->update(['status' => DocumentReviewStatus::Invalid]),
            'cancelled' => $source->update(['cancelled_at' => now()]),
            'agency' => $source->update(['agency_id' => Agency::create(['name' => 'Other agency', 'is_active' => true])->id]),
            'inactive' => $source->category->update(['is_active' => false]),
        };

        $errors = TokenChecklistService::missingForSubmission($target->fresh());

        $this->assertSame(['documents.'.$requirement->id => 'The reused Company profile and registration document is no longer current and verified. Upload a current copy or choose another verified document.'], $errors);
        $this->assertDatabaseHas('token_checklist_items', ['token_id' => $target->id, 'attested_document_id' => $document->id]);
    }

    public function test_a_submitted_applications_reused_version_remains_readable_after_the_source_is_replaced(): void
    {
        Storage::fake('local');
        [$portal, $requirement, $source] = $this->application();
        $source->update(['is_draft' => false]);
        $document = $this->document($source, $requirement, encrypted: true);
        $target = $this->token($portal, $requirement, $source->company_id);
        $target->checklistItems()->create(['document_requirement_id' => $requirement->id, 'attested_document_id' => $document->id]);
        $target->update(['is_draft' => false]);
        $document->update(['superseded_at' => now()]);

        $this->actingAs($portal)->get(route('portal.tokens.documents.preview', [$target->id, $document]))
            ->assertStreamedContent(self::PDF);
    }

    /** @return array{User, DocumentRequirement, Token} */
    private function application(): array
    {
        $agency = Agency::create(['name' => 'Dhaka agency', 'is_active' => true]);
        $portal = User::factory()->create(['role_id' => Role::where('name', 'agency')->sole()->id, 'agency_id' => $agency->id, 'is_active' => true]);
        $requirement = DocumentRequirement::factory()->restricted()->create([
            'token_category_id' => TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true])->id,
            'name' => 'Company profile and registration', 'reusable_for_company' => true,
        ]);
        $token = $this->token($portal, $requirement, Company::create(['name' => 'Harbour company', 'is_active' => true])->id);

        return [$portal, $requirement, $token];
    }

    private function token(User $portal, DocumentRequirement $requirement, int $companyId): Token
    {
        return Token::create([
            'token_number' => 'DRAFT-'.fake()->unique()->numerify('########'), 'token_category_id' => $requirement->token_category_id,
            'company_id' => $companyId, 'agency_id' => $portal->agency_id, 'received_on' => today(),
            'created_by' => $portal->id, 'is_draft' => true, 'submitted_via' => 'portal', 'file_status' => 'pending', 'recommended_workers' => 0,
        ]);
    }

    private function document(Token $token, DocumentRequirement $requirement, bool $encrypted = false): Document
    {
        $item = $token->checklistItems()->create(['document_requirement_id' => $requirement->id, 'status' => DocumentReviewStatus::Verified]);
        $path = 'documents/tokens/'.$token->id.'/checklist/registration.pdf'.($encrypted ? '.enc' : '');
        Storage::disk('local')->put($path, $encrypted ? Crypt::encryptString(self::PDF) : self::PDF);

        return Document::create([
            'token_id' => $token->id, 'token_checklist_item_id' => $item->id, 'type' => Document::CHECKLIST_TYPE, 'version' => 1,
            'original_name' => 'registration.pdf', 'path' => $path, 'mime_type' => 'application/pdf', 'size' => strlen(self::PDF), 'uploaded_by' => $token->created_by,
        ]);
    }
}
