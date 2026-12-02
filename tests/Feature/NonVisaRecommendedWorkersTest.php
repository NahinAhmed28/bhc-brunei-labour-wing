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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class NonVisaRecommendedWorkersTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['CPA', 0])]
    #[TestWith(['CPA', 1])]
    #[TestWith(['CPA', 2])]
    #[TestWith(['OTHER', 2])]
    public function test_non_visa_categories_submit_the_chosen_workers_without_dls_fields(string $code, int $recommended): void
    {
        Storage::fake('local');
        [$portal, $company, $category, $worker] = $this->dependencies($code);
        $documents = [];
        for ($slot = 1; $slot <= $recommended; $slot++) {
            $documents[$worker->id.'-'.$slot] = UploadedFile::fake()->create('worker-'.$slot.'.pdf', 10, 'application/pdf');
        }

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id,
            'recommended_workers' => $recommended, 'required_worker_changes' => 8,
            'demanded_workers' => 100, 'pre_selected' => true, 'documents' => $documents,
        ]);

        $token = Token::sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $token));
        $this->assertSame($recommended, $token->recommendedWorkerCount());
        $this->assertSame($recommended, $token->recommended_workers);
        $this->assertSame($recommended, $token->checklistItems()->count());
        $this->assertNull($token->demanded_workers);
        $this->assertFalse($token->pre_selected);
        $this->assertSame($code === 'CPA' ? 8 : null, $token->workerQuantity());
        $this->assertSame($recommended === 0 ? [] : range(1, $recommended), $token->checklistItems()->orderBy('recommended_worker')->pluck('recommended_worker')->all());
        if ($recommended > 0) {
            Storage::disk('local')->assertExists($token->documents()->pluck('path')->all());
        } else {
            Storage::disk('local')->assertEmpty();
        }
    }

    #[TestWith([null, 'Choose how many recommended workers this application has.'])]
    #[TestWith([-1, 'The recommended workers field must be at least 0.'])]
    #[TestWith([3, 'The recommended workers field must not be greater than 2.'])]
    public function test_non_visa_submissions_require_a_count_from_zero_to_two(?int $recommended, string $message): void
    {
        [$portal, $company, $category] = $this->dependencies('CPA');

        $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id,
            'required_worker_changes' => 8, 'recommended_workers' => $recommended,
        ])->assertSessionHasErrors(['recommended_workers' => $message]);

        $this->assertDatabaseCount('tokens', 0);
    }

    public function test_a_non_visa_draft_can_choose_workers_later_and_keeps_the_count_fixed_during_corrections(): void
    {
        Storage::fake('local');
        [$portal, $company, $category, $worker] = $this->dependencies('CPA');
        $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'action' => 'draft', 'company_id' => $company->id, 'token_category_id' => $category->id,
        ])->assertSessionHasNoErrors();
        $draft = Token::withDrafts()->sole();
        $this->assertTrue($draft->is_draft);
        $this->assertNull($draft->recommended_workers);

        $this->put(route('portal.tokens.update', $draft), [
            'action' => 'submit', 'token_category_id' => $category->id, 'required_worker_changes' => 8,
            'recommended_workers' => 2, 'documents' => [
                $worker->id.'-1' => UploadedFile::fake()->create('worker-one.pdf', 10, 'application/pdf'),
                $worker->id.'-2' => UploadedFile::fake()->create('worker-two.pdf', 10, 'application/pdf'),
            ],
        ])->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $draft));
        $token = Token::sole();
        $token->update(['file_status' => 'returned']);
        $token->feedback()->create(['round' => 1, 'message' => 'Replace the first worker document.', 'created_by' => $portal->id]);
        $token->checklistItems()->where('recommended_worker', 1)->update(['status' => DocumentReviewStatus::Invalid->value]);
        $token->checklistItems()->where('recommended_worker', 2)->update(['status' => DocumentReviewStatus::Verified->value]);

        $this->put(route('portal.tokens.update', $token), [
            'action' => 'save', 'required_worker_changes' => 8, 'recommended_workers' => 0,
            'documents' => [$worker->id.'-1' => UploadedFile::fake()->create('corrected.pdf', 10, 'application/pdf')],
        ])->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $token));

        $token->refresh();
        $this->assertSame(2, $token->recommendedWorkerCount());
        $this->assertFalse($token->pre_selected);
        $this->assertSame(DocumentReviewStatus::Pending, $token->checklistItems()->where('recommended_worker', 1)->sole()->status);
        $this->assertSame(DocumentReviewStatus::Verified, $token->checklistItems()->where('recommended_worker', 2)->sole()->status);
        $this->assertDatabaseHas('documents', ['token_id' => $token->id, 'original_name' => 'corrected.pdf', 'version' => 2]);
        $original = Document::where('token_id', $token->id)->where('original_name', 'worker-one.pdf')->sole();
        $this->assertNotNull($original->superseded_at);
        Storage::disk('local')->assertExists($original->path);
    }

    public function test_visa_attestation_excludes_recommended_workers(): void
    {
        [$portal, $company, $category] = $this->dependencies('VA');

        $response = $this->actingAs($portal)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id,
            'required_visa_attestation' => 8, 'recommended_workers' => 2, 'pre_selected' => true,
        ]);

        $token = Token::sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $token));
        $this->assertNull($token->recommended_workers);
        $this->assertSame(0, $token->recommendedWorkerCount());
        $this->assertFalse($token->supportsRecommendedWorkers());
        $this->assertFalse($token->pre_selected);
        $this->assertSame(8, $token->workerQuantity());
    }

    public function test_reusing_a_company_document_requires_confirmation_even_without_the_form_source_switch(): void
    {
        Storage::fake('local');
        [$portal, $company, $category] = $this->dependencies('CPA');
        $profile = DocumentRequirement::factory()->for($category, 'category')->restricted()->create([
            'name' => 'Company profile and registration', 'reusable_for_company' => true,
        ]);
        $earlier = Token::create([
            'token_number' => 'CPA-EARLIER', 'token_category_id' => $category->id,
            'company_id' => $company->id, 'agency_id' => $portal->agency_id, 'created_by' => $portal->id,
            'file_status' => 'approved', 'received_on' => today(), 'is_draft' => false,
        ]);
        $item = $earlier->checklistItems()->create(['document_requirement_id' => $profile->id, 'status' => DocumentReviewStatus::Verified]);
        Storage::disk('local')->put('documents/profile.pdf', '%PDF-1.4');
        $document = Document::create([
            'token_id' => $earlier->id, 'token_checklist_item_id' => $item->id, 'type' => Document::CHECKLIST_TYPE,
            'version' => 1, 'original_name' => 'profile.pdf', 'path' => 'documents/profile.pdf',
            'mime_type' => 'application/pdf', 'size' => 8, 'uploaded_by' => $portal->id,
        ]);
        $payload = [
            'company_id' => $company->id, 'token_category_id' => $category->id,
            'required_worker_changes' => 8, 'recommended_workers' => 0, 'reused_documents' => [$profile->id => $document->id],
        ];

        $invalid = $this->actingAs($portal)->post(route('portal.tokens.store'), $payload)
            ->assertSessionHasErrors(['reuse_confirmed.'.$profile->id => 'Confirm that the reused Company profile and registration document is still valid, unchanged, and authorized for this company.']);
        $this->assertDatabaseCount('tokens', 1);
        $session = config('session.cookie');
        $this->withCookie($session, $invalid->getCookie($session)->getValue())->get(route('portal.tokens.create'))
            ->assertSee('data-initial-step="3"', false)
            ->assertSee('name="reuse_confirmed['.$profile->id.']"', false);

        $response = $this->post(route('portal.tokens.store'), $payload + ['reuse_confirmed' => [$profile->id => true]]);
        $token = Token::whereKeyNot($earlier->id)->sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('portal.tokens.show', $token));
        $this->assertSame($document->id, $token->checklistItems()->where('document_requirement_id', $profile->id)->sole()->attested_document_id);
        Storage::disk('local')->assertExists('documents/profile.pdf');
    }

    /** @return array{User, Company, TokenCategory, ?DocumentRequirement} */
    private function dependencies(string $code): array
    {
        $agency = Agency::create(['name' => 'Agency', 'is_active' => true]);
        $portal = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'agency'], ['label' => 'Agency'])->id,
            'agency_id' => $agency->id, 'is_active' => true,
        ]);
        $company = Company::create(['name' => 'Company', 'is_active' => true]);
        $category = TokenCategory::create(['name' => $code, 'code' => $code, 'is_active' => true]);
        $worker = $code === 'VA' ? null : DocumentRequirement::factory()->for($category, 'category')->create([
            'name' => 'Recommended worker', 'per_recommended_worker' => true,
        ]);

        return [$portal, $company, $category, $worker];
    }
}
