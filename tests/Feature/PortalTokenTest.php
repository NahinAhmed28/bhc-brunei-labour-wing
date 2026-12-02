<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Document;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenActivity;
use App\Models\TokenCategory;
use App\Models\TokenFeedback;
use App\Models\User;
use App\Models\Worker;
use App\TokenActivityEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class PortalTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_agency_users_can_submit_a_demand_letter_pdf_with_their_new_token(): void
    {
        Storage::fake('local');
        [$user, $company, $agency, $category] = $this->dependencies();

        $response = $this->actingAs($user)->post(route('portal.tokens.store'), [
            'company_id' => $company->id,
            'token_category_id' => $category->id, 'demanded_workers' => 10, 'recommended_workers' => 0,
            'demand_letter' => UploadedFile::fake()->create('signed-demand.pdf', 100, 'application/pdf'),
        ]);

        $token = Token::sole();
        $document = Document::sole();
        $response->assertRedirect(route('portal.tokens.show', $token))->assertSessionHas('success', 'Token and demand letter submitted.');
        $this->assertDatabaseHas('documents', [
            'id' => $document->id, 'token_id' => $token->id, 'worker_id' => null,
            'type' => 'demand-letter', 'version' => 1, 'original_name' => 'signed-demand.pdf',
            'uploaded_by' => $user->id, 'mime_type' => 'application/pdf',
        ]);
        $this->assertNotNull($document->collection_key);
        $this->assertDatabaseHas('audit_logs', ['action' => 'upload-document', 'record_id' => (string) $document->id, 'user_id' => $user->id]);
        $activity = TokenActivity::where('event', TokenActivityEvent::DocumentUploaded)->sole();
        $this->assertSame($user->id, $activity->actor_id);
        $this->assertSame($document->id, $activity->changes['documents'][0]['document_id']);
        $this->assertSame(1, $activity->changes['documents'][0]['version']);
        Storage::disk('local')->assertExists($document->path);
    }

    #[TestWith(['image.png', 'image/png', 10])]
    #[TestWith(['letter.php', 'application/pdf', 10])]
    #[TestWith(['letter.pdf', 'application/pdf', 10241])]
    public function test_invalid_demand_letter_uploads_do_not_create_tokens_or_files(string $name, string $mime, int $size): void
    {
        Storage::fake('local');
        [$user, $company, $agency, $category] = $this->dependencies();

        $this->actingAs($user)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id,
            'demanded_workers' => 10,
            'demand_letter' => UploadedFile::fake()->create($name, $size, $mime),
        ])->assertSessionHasErrors('demand_letter');

        $this->assertDatabaseCount('tokens', 0);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('token_activities', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_failed_document_activity_rolls_back_submission_and_removes_the_uploaded_file(): void
    {
        Storage::fake('local');
        Exceptions::fake();
        [$user, $company, $agency, $category] = $this->dependencies();
        TokenActivity::creating(function (TokenActivity $activity): void {
            if ($activity->event === TokenActivityEvent::DocumentUploaded) {
                throw new RuntimeException('Document activity could not be recorded.');
            }
        });

        try {
            $this->actingAs($user)->post(route('portal.tokens.store'), [
                'company_id' => $company->id, 'token_category_id' => $category->id,
                'demanded_workers' => 10, 'recommended_workers' => 0,
                'demand_letter' => UploadedFile::fake()->create('letter.pdf', 10, 'application/pdf'),
            ])->assertInternalServerError();
        } finally {
            Event::forget('eloquent.creating: '.TokenActivity::class);
        }

        Exceptions::assertReported(RuntimeException::class);
        $this->assertDatabaseCount('tokens', 0);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('token_activities', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_demand_letter_on_a_token_edit_requires_the_existing_document_version_flow(): void
    {
        Storage::fake('local');
        [$user, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($user, $company, $agency, $category);
        $this->sendBack($token);

        $this->actingAs($user)->put(route('portal.tokens.update', $token), [
            'token_category_id' => $category->id, 'demanded_workers' => 20,
            'demand_letter' => UploadedFile::fake()->create('letter.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors(['demand_letter' => 'Upload a new document version from the token page.']);

        $this->assertSame(10, $token->fresh()->demanded_workers);
        $this->assertDatabaseCount('documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_portal_submission_saves_the_optional_note_description(): void
    {
        [$user, $company, $agency, $category] = $this->dependencies();

        $this->actingAs($user)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'demanded_workers' => 10, 'recommended_workers' => 0,
            'portal_notes' => 'Workers will travel in two groups.',
        ])->assertRedirect();

        $this->assertSame('Workers will travel in two groups.', Token::sole()->portal_notes);
    }

    public function test_note_description_longer_than_5000_characters_is_rejected_on_submission(): void
    {
        [$user, $company, $agency, $category] = $this->dependencies();

        $response = $this->actingAs($user)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'demanded_workers' => 10,
            'portal_notes' => str_repeat('a', 5001),
        ]);

        $response->assertSessionHasErrors(['portal_notes' => 'The note / description field must not be greater than 5000 characters.']);
        $this->assertDatabaseCount('tokens', 0);
    }

    public function test_agency_users_can_choose_another_active_company_on_creation(): void
    {
        [$user, $company, $agency, $category] = $this->dependencies();
        $chosenCompany = Company::create(['name' => 'Chosen active company', 'is_active' => true]);

        $this->actingAs($user)->post(route('portal.tokens.store'), [
            'company_id' => $chosenCompany->id, 'token_category_id' => $category->id, 'demanded_workers' => 10, 'recommended_workers' => 0,
        ])->assertRedirect();

        $this->assertDatabaseHas('tokens', ['company_id' => $chosenCompany->id, 'agency_id' => $agency->id]);
    }

    public function test_agency_submission_requires_a_company(): void
    {
        [$user, , , $category] = $this->dependencies();

        $this->actingAs($user)->post(route('portal.tokens.store'), [
            'token_category_id' => $category->id, 'demanded_workers' => 10,
        ])->assertSessionHasErrors('company_id');

        $this->assertDatabaseCount('tokens', 0);
    }

    public function test_portal_submission_forces_the_users_agency_and_discards_staff_fields(): void
    {
        [$user, $company, $agency, $category] = $this->dependencies();
        $otherAgency = Agency::create(['name' => 'Other agency']);
        $this->freezeTime();

        $response = $this->actingAs($user)->post(route('portal.tokens.store'), [
            'company_id' => $company->id,
            'agency_id' => $otherAgency->id,
            'token_category_id' => $category->id,
            'demanded_workers' => 25,
            'recommended_workers' => 1,
            'pre_selected' => true,
            'token_number' => 'FORGED',
            'received_on' => '2000-01-01',
            'received_by' => 'Forged officer',
            'current_holder_id' => $user->id,
            'bhc_number' => 'FORGED',
            'receipt_number' => 'FORGED',
            'file_status' => 'approved',
            'boesl_status' => 'sent',
            'approved_workers' => 100,
            'site_visit_required' => true,
            'remarks' => 'Forged internal remarks',
            'cancelled_at' => now(),
        ]);

        $token = Token::sole();
        $response->assertRedirect(route('portal.tokens.show', $token));
        $this->assertDatabaseHas('tokens', [
            'id' => $token->id, 'agency_id' => $agency->id, 'company_id' => $company->id,
            'created_by' => $user->id, 'submitted_via' => 'portal', 'current_holder_id' => null,
            'demanded_workers' => 25, 'pre_selected' => true, 'recommended_workers' => 1, 'file_status' => 'pending',
            'boesl_status' => 'pending', 'approved_workers' => 0, 'bhc_number' => null,
            'receipt_number' => null, 'remarks' => null, 'site_visit_required' => false,
            'cancelled_at' => null, 'received_by' => null,
        ]);
        $this->assertSame(today()->toDateString(), $token->received_on->toDateString());
        $this->assertMatchesRegularExpression('/^DLS-\d{8}$/', $token->token_number);
        $this->assertDatabaseHas('token_activities', ['token_id' => $token->id, 'event' => 'submitted', 'actor_id' => $user->id]);
    }

    #[TestWith(['DLS', 'demanded_workers'])]
    #[TestWith(['VA', 'required_visa_attestation'])]
    #[TestWith(['CPA', 'required_worker_changes'])]
    public function test_portal_demands_require_only_the_category_specific_quantity(string $code, string $field): void
    {
        [$user, $company, $agency, $category] = $this->dependencies();
        $category->update(['code' => $code]);
        $data = ['company_id' => $company->id, 'token_category_id' => $category->id];

        $this->actingAs($user)->post(route('portal.tokens.store'), $data)->assertSessionHasErrors($field);
        $this->assertDatabaseCount('tokens', 0);

        $this->post(route('portal.tokens.store'), $data + [
            'demanded_workers' => 12, 'required_visa_attestation' => 12, 'required_worker_changes' => 12, 'pre_selected' => false, 'recommended_workers' => 2,
        ])->assertRedirect();

        $token = Token::sole();
        $this->assertSame(12, (int) $token->$field);
        foreach (array_diff(['demanded_workers', 'required_visa_attestation', 'required_worker_changes'], [$field]) as $excluded) {
            $this->assertNull($token->$excluded);
        }
        $this->assertSame($code === 'VA' ? null : 2, $token->recommended_workers);
        $this->assertSame($code === 'DLS', $token->pre_selected);
    }

    public function test_portal_updates_cannot_reassign_either_owning_entity(): void
    {
        [$user, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($user, $company, $agency, $category);
        $this->sendBack($token);
        $otherCompany = Company::create(['name' => 'Other company']);
        $otherAgency = Agency::create(['name' => 'Other agency']);

        $this->actingAs($user)->put(route('portal.tokens.update', $token), [
            'company_id' => $otherCompany->id, 'agency_id' => $otherAgency->id,
            'token_category_id' => $category->id, 'demanded_workers' => 20,
            'file_status' => 'approved', 'remarks' => 'Forged',
        ])->assertRedirect(route('portal.tokens.show', $token));

        $this->assertDatabaseHas('tokens', [
            'id' => $token->id, 'agency_id' => $agency->id, 'company_id' => $company->id,
            'demanded_workers' => 20, 'file_status' => 'pending', 'remarks' => null,
        ]);
    }

    public function test_inactive_or_deleted_choices_are_rejected(): void
    {
        [$user, $company, $agency, $category] = $this->dependencies();
        $company->update(['is_active' => false]);
        $this->actingAs($user)->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'demanded_workers' => 5,
        ])->assertSessionHasErrors('company_id');

        $company->update(['is_active' => true]);
        $company->delete();
        $category->update(['is_active' => false]);
        $this->post(route('portal.tokens.store'), [
            'company_id' => $company->id, 'token_category_id' => $category->id, 'demanded_workers' => 5,
        ])->assertSessionHasErrors(['company_id', 'token_category_id']);
        $this->assertDatabaseCount('tokens', 0);
    }

    public function test_lists_search_and_dashboard_include_only_the_agencys_tokens_even_created_by_staff(): void
    {
        [$user, $company, $agency, $category] = $this->dependencies();
        $own = $this->token($user, $company, $agency, $category, ['token_number' => 'OWN-REFERENCE']);
        $staff = User::factory()->create();
        $own->update(['created_by' => $staff->id]);
        $other = $this->token($user, $company, Agency::create(['name' => 'Other Agency']), $category, ['token_number' => 'OTHER-REFERENCE']);

        $this->actingAs($user)->get(route('portal.tokens.index'))
            ->assertSeeText('OWN-REFERENCE')->assertDontSeeText('OTHER-REFERENCE');
        $this->get(route('portal.tokens.index', ['q' => 'OTHER-REFERENCE']))->assertDontSeeText('OTHER-REFERENCE');
        $this->get(route('portal.dashboard'))->assertViewHas('counts', fn (array $counts): bool => $counts['total'] === 1)
            ->assertDontSeeText('OTHER-REFERENCE');
        $this->get(route('portal.tokens.show', $own))->assertOk();
        $this->get(route('portal.tokens.show', $other))->assertNotFound();
        $this->get(route('portal.tokens.edit', $other))->assertNotFound();
        $this->put(route('portal.tokens.update', $other), [])->assertForbidden();
        $this->post(route('portal.tokens.resubmit', $other), [])->assertNotFound();
    }

    #[TestWith(['agency'])]
    #[TestWith(['company'])]
    public function test_portal_users_cannot_reach_any_staff_page_or_action(string $role): void
    {
        [$user, $company, $agency, $category] = $this->dependencies($role);
        $token = $this->token($user, $company, $agency, $category);
        $this->actingAs($user);

        foreach (['dashboard', 'workers.index', 'workers.create', 'reports.index', 'audit.index', 'companies.index', 'agencies.index', 'token-categories.index', 'users.index', 'configuration', 'tokens.index', 'tokens.create'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
        foreach (['tokens.show', 'tokens.edit', 'tokens.modal', 'tokens.pdf', 'tokens.workers.modal'] as $route) {
            $this->get(route($route, $token))->assertForbidden();
        }
        $this->post(route('tokens.store'), [])->assertForbidden();
        $this->put(route('tokens.update', $token), [])->assertForbidden();
        $this->post(route('tokens.cancel', $token), ['reason' => 'Forged'])->assertForbidden();
        $this->post(route('tokens.receive', $token), [])->assertForbidden();
        $this->post(route('tokens.feedback.store', $token), ['message' => 'Forged'])->assertForbidden();
        $this->post(route('tokens.documents.store', $token), [])->assertForbidden();
        $this->assertDatabaseCount('token_feedback', 0);
    }

    public function test_company_users_cannot_use_the_portal(): void
    {
        [$user, $company, $agency, $category] = $this->dependencies('company');
        $token = $this->token($user, $company, $agency, $category);

        $this->assertFalse($user->canAccessPortal());
        $this->actingAs($user)->get(route('portal.dashboard'))->assertForbidden();
        $this->get(route('portal.tokens.index'))->assertForbidden();
        $this->get(route('portal.tokens.show', $token))->assertForbidden();
    }

    public function test_portal_document_access_is_scoped_to_the_token_and_excludes_worker_documents(): void
    {
        Storage::fake('local');
        [$user, $company, $agency, $category] = $this->dependencies();
        $own = $this->token($user, $company, $agency, $category);
        $other = $this->token($user, $company, Agency::create(['name' => 'Other agency']), $category);
        $document = $this->document($own, $user);
        $otherDocument = $this->document($other, $user);
        $worker = Worker::create(['token_id' => $own->id, 'full_name' => 'Private Worker', 'passport_number' => 'PRIVATE-123', 'created_by' => $user->id]);
        $workerDocument = $this->document($own, $user, ['worker_id' => $worker->id]);

        $this->actingAs($user)->get(route('portal.tokens.documents.download', [$own, $document]))->assertDownload('letter.pdf');
        $this->get(route('portal.tokens.documents.preview', [$own, $document]))->assertOk();
        $this->get(route('portal.tokens.documents.download', [$other, $otherDocument]))->assertNotFound();
        $this->get(route('portal.tokens.documents.preview', [$other, $otherDocument]))->assertNotFound();
        $this->get(route('portal.tokens.documents.download', [$own, $otherDocument]))->assertNotFound();
        $this->get(route('portal.tokens.documents.download', [$own, $workerDocument]))->assertNotFound();
        $this->get(route('portal.tokens.documents.preview', [$own, $workerDocument]))->assertNotFound();
        $this->get(route('documents.download', $document))->assertForbidden();
        $this->get(route('documents.preview', $document))->assertForbidden();
        $this->get(route('portal.tokens.show', $own))->assertDontSeeText('Private Worker')->assertDontSeeText('PRIVATE-123');
    }

    #[TestWith(['approved', false])]
    #[TestWith(['cancelled', false])]
    #[TestWith(['pending', true])]
    public function test_locked_tokens_allow_reading_but_forbid_all_portal_writes(string $status, bool $cancelled): void
    {
        Storage::fake('local');
        [$user, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($user, $company, $agency, $category, ['file_status' => $status, 'cancelled_at' => $cancelled ? now() : null]);
        $this->sendBack($token);
        $document = $this->document($token, $user);

        $this->actingAs($user)->get(route('portal.tokens.show', $token))->assertOk();
        $this->get(route('portal.tokens.documents.download', [$token, $document]))->assertDownload('letter.pdf');
        $this->get(route('portal.tokens.edit', $token))->assertForbidden();
        $this->put(route('portal.tokens.update', $token), [])->assertForbidden();
        $this->post(route('portal.tokens.documents.store', $token), [])->assertForbidden();
        $this->put(route('portal.tokens.documents.update', [$token, $document]), [])->assertForbidden();
        $this->post(route('portal.tokens.resubmit', $token), [])->assertForbidden();
        $this->assertDatabaseCount('documents', 1);
        $this->assertDatabaseCount('token_activities', 0);
    }

    public function test_portal_uploads_keep_previous_versions_and_cannot_replace_another_tokens_document(): void
    {
        Storage::fake('local');
        [$user, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($user, $company, $agency, $category);
        $this->sendBack($token);
        $other = $this->token($user, $company, Agency::create(['name' => 'Other agency']), $category);
        $otherDocument = $this->document($other, $user);
        $data = ['type' => 'demand-letter', 'file' => UploadedFile::fake()->create('demand.pdf', 10, 'application/pdf')];

        $this->actingAs($user)->post(route('portal.tokens.documents.store', $token), $data)->assertRedirect();
        $original = $token->documents()->sole();
        $this->put(route('portal.tokens.documents.update', [$token, $original]), [
            'type' => 'demand-letter', 'file' => UploadedFile::fake()->create('updated.pdf', 10, 'application/pdf'),
        ])->assertRedirect();

        $this->assertDatabaseHas('documents', ['id' => $original->id, 'version' => 1, 'deleted_at' => null]);
        $this->assertDatabaseHas('documents', ['token_id' => $token->id, 'collection_key' => $original->collection_key, 'version' => 2, 'original_name' => 'updated.pdf']);
        Storage::disk('local')->assertExists($original->path);
        $this->put(route('portal.tokens.documents.update', [$token, $otherDocument]), $data)->assertNotFound();
        $this->post(route('portal.tokens.documents.store', $other), $data)->assertNotFound();
    }

    public function test_policy_preserves_staff_permissions_and_requires_active_portal_ownership(): void
    {
        [$portal, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $this->sendBack($token);
        foreach (['super-admin', 'administrator', 'data-entry', 'viewer'] as $roleName) {
            $role = Role::firstOrCreate(['name' => $roleName], ['label' => $roleName]);
            $staff = User::factory()->create(['role_id' => $role->id]);
            $this->assertTrue(Gate::forUser($staff)->allows('view', $token));
            $this->assertSame(in_array($roleName, ['super-admin', 'administrator'], true), Gate::forUser($staff)->allows('update', $token));
        }
        $this->assertTrue(Gate::forUser($portal)->allows('update', $token));
        $companyUser = User::factory()->create(['role_id' => Role::where('name', 'company')->sole()->id, 'company_id' => $company->id, 'is_active' => true]);
        $this->assertFalse(Gate::forUser($companyUser)->allows('view', $token));
        $token->update(['file_status' => 'approved']);
        $this->assertFalse(Gate::forUser($portal)->allows('update', $token));
        $this->assertTrue(Gate::forUser($portal)->allows('view', $token));
        $agency->update(['is_active' => false]);
        $this->assertFalse(Gate::forUser($portal)->allows('view', $token));
    }

    /** @return array{User, Company, Agency, TokenCategory} */
    private function dependencies(string $roleName = 'agency'): array
    {
        $company = Company::create(['name' => 'Portal Company']);
        $agency = Agency::create(['name' => 'Portal Agency']);
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS']);
        $role = Role::where('name', $roleName)->sole();
        $user = User::factory()->create(['role_id' => $role->id, 'is_active' => true, $roleName.'_id' => $roleName === 'agency' ? $agency->id : $company->id]);

        return [$user, $company, $agency, $category];
    }

    private function token(User $user, Company $company, Agency $agency, TokenCategory $category, array $attributes = []): Token
    {
        return Token::create($attributes + [
            'token_number' => 'PORTAL-'.fake()->unique()->numerify('########'),
            'company_id' => $company->id, 'agency_id' => $agency->id, 'token_category_id' => $category->id,
            'received_on' => today(), 'demanded_workers' => 10, 'created_by' => $user->id, 'submitted_via' => 'portal',
        ]);
    }

    /** Open feedback from the High Commission, which reopens the token for portal changes. */
    private function sendBack(Token $token): TokenFeedback
    {
        return TokenFeedback::create([
            'token_id' => $token->id, 'round' => 1, 'message' => 'Please update the demand letter.',
            'created_by' => User::factory()->create()->id,
        ]);
    }

    private function document(Token $token, User $user, array $attributes = []): Document
    {
        $path = 'documents/tokens/'.$token->id.'/'.fake()->uuid().'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 example');

        return Document::create($attributes + [
            'token_id' => $token->id, 'type' => 'demand-letter', 'collection_key' => fake()->uuid(),
            'version' => 1, 'original_name' => 'letter.pdf', 'path' => $path,
            'mime_type' => 'application/pdf', 'size' => 16, 'uploaded_by' => $user->id,
        ]);
    }
}
