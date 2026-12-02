<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentRequirement;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use Database\Factories\DocumentRequirementFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ChecklistDocumentAccessTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['super-admin', true])]
    #[TestWith(['administrator', true])]
    #[TestWith(['data-entry', false])]
    #[TestWith(['viewer', false])]
    public function test_passport_and_wage_record_files_open_only_for_administrators_among_staff(string $role, bool $canOpen): void
    {
        Storage::fake('local');
        $passport = $this->checklistDocument(DocumentRequirement::factory()->restricted());
        $this->actingAs($this->user($role));

        $download = $this->get(route('documents.download', $passport));
        $preview = $this->get(route('documents.preview', $passport));

        $canOpen ? $download->assertDownload('passport.pdf') : $download->assertForbidden();
        $canOpen ? $preview->assertOk() : $preview->assertForbidden();
    }

    public function test_other_checklist_files_stay_open_to_every_staff_role(): void
    {
        Storage::fake('local');
        $letter = $this->checklistDocument(DocumentRequirement::factory());

        $this->actingAs($this->user('viewer'))->get(route('documents.download', $letter))->assertDownload('passport.pdf');
    }

    public function test_opening_a_restricted_file_is_audited(): void
    {
        Storage::fake('local');
        $passport = $this->checklistDocument(DocumentRequirement::factory()->restricted());
        $admin = $this->user('administrator');

        $this->actingAs($admin)->get(route('documents.preview', $passport))->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'preview-document', 'record_id' => (string) $passport->id, 'user_id' => $admin->id]);
    }

    public function test_the_owning_agency_opens_its_own_checklist_files_but_never_another_agencys(): void
    {
        Storage::fake('local');
        $own = $this->checklistDocument(DocumentRequirement::factory()->restricted());
        $other = $this->checklistDocument(DocumentRequirement::factory()->restricted(), Agency::create(['name' => 'Other Agency', 'is_active' => true]));
        $portal = $this->user('agency', ['agency_id' => $own->token->agency_id]);
        $this->actingAs($portal);

        $this->get(route('portal.tokens.documents.download', [$own->token_id, $own]))->assertDownload('passport.pdf');
        $this->get(route('portal.tokens.documents.preview', [$own->token_id, $own]))->assertOk();
        $this->get(route('portal.tokens.documents.download', [$other->token_id, $other]))->assertNotFound();
        $this->get(route('portal.tokens.documents.download', [$own->token_id, $other]))->assertNotFound();
    }

    public function test_a_linked_document_opens_through_the_token_that_links_it_but_never_for_another_agency(): void
    {
        Storage::fake('local');
        $verified = $this->checklistDocument(DocumentRequirement::factory()->restricted());
        $linking = $this->checklistDocument(DocumentRequirement::factory())->token;
        $linking->checklistItems()->update(['attested_document_id' => $verified->id]);
        $verified->token->delete();
        $otherAgency = Agency::create(['name' => 'Other Agency', 'is_active' => true]);
        $otherToken = $this->checklistDocument(DocumentRequirement::factory(), $otherAgency)->token;

        $this->actingAs($this->user('agency', ['agency_id' => $linking->agency_id]));
        $this->get(route('portal.tokens.documents.preview', [$linking->id, $verified]))->assertOk();
        $this->get(route('portal.tokens.documents.download', [$linking->id, $verified]))->assertDownload('passport.pdf');

        $this->actingAs($this->user('agency', ['agency_id' => $otherAgency->id]));
        $this->get(route('portal.tokens.documents.preview', [$linking->id, $verified]))->assertNotFound();
        $this->get(route('portal.tokens.documents.download', [$otherToken->id, $verified]))->assertNotFound();
    }

    public function test_draft_files_stay_hidden_from_staff_until_submission(): void
    {
        Storage::fake('local');
        $document = $this->checklistDocument(DocumentRequirement::factory());
        Token::whereKey($document->token_id)->update(['is_draft' => true]);

        $this->actingAs($this->user('super-admin'))->get(route('documents.download', $document))->assertNotFound();
        $this->get(route('documents.preview', $document))->assertNotFound();
    }

    private function checklistDocument(DocumentRequirementFactory $requirement, ?Agency $agency = null): Document
    {
        $category = TokenCategory::firstOrCreate(['code' => 'VA'], ['name' => 'Visa Attestation', 'is_active' => true]);
        $requirement = $requirement->for($category, 'category')->create();
        $uploader = User::factory()->create();
        $token = Token::create([
            'token_number' => 'VA-'.fake()->unique()->numerify('########'), 'token_category_id' => $category->id,
            'company_id' => Company::firstOrCreate(['name' => 'Harbour Company'], ['is_active' => true])->id,
            'agency_id' => ($agency ?? Agency::firstOrCreate(['name' => 'Dhaka Agency'], ['is_active' => true]))->id,
            'received_on' => today(), 'required_visa_attestation' => 2, 'created_by' => $uploader->id, 'submitted_via' => 'portal',
        ]);
        $item = $token->checklistItems()->create(['document_requirement_id' => $requirement->id]);
        $path = 'documents/tokens/'.$token->id.'/checklist/'.fake()->uuid().'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 checklist');

        return Document::create([
            'token_id' => $token->id, 'token_checklist_item_id' => $item->id, 'type' => Document::CHECKLIST_TYPE, 'version' => 1,
            'original_name' => 'passport.pdf', 'path' => $path, 'mime_type' => 'application/pdf', 'size' => 18, 'uploaded_by' => $uploader->id,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function user(string $role, array $attributes = []): User
    {
        return User::factory()->create($attributes + ['role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true]);
    }
}
