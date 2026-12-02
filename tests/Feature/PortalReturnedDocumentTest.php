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
use App\TokenActivityEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PortalReturnedDocumentTest extends TestCase
{
    use RefreshDatabase;

    private const NOTE = 'Corrected the worker quantity and added the signature.';

    public function test_sent_back_token_accepts_a_new_demand_letter_version_with_its_note(): void
    {
        Storage::fake('local');
        [$portal, $token, $original] = $this->sentBackTokenWithDemandLetter();

        $response = $this->actingAs($portal)->from(route('portal.tokens.show', $token))->put(route('portal.tokens.documents.update', [$token, $original]), [
            'type' => 'demand-letter',
            'file' => UploadedFile::fake()->create('corrected-demand.pdf', 20, 'application/pdf'),
            'portal_notes' => self::NOTE,
        ]);

        $newVersion = Document::where('version', 2)->sole();
        $response->assertRedirect(route('portal.tokens.show', $token))->assertSessionHas('success', 'Demand Letter updated to version 2.');
        $this->assertDatabaseHas('documents', [
            'id' => $newVersion->id, 'token_id' => $token->id, 'type' => 'demand-letter',
            'collection_key' => $original->collection_key, 'original_name' => 'corrected-demand.pdf', 'uploaded_by' => $portal->id,
        ]);
        $this->assertNotSoftDeleted($original);
        $this->assertSame(self::NOTE, $token->fresh()->portal_notes);
        $upload = TokenActivity::where('event', TokenActivityEvent::DocumentUploaded)->sole();
        $this->assertSame(self::NOTE, $upload->note);
        $this->assertSame([
            'type' => 'demand-letter', 'name' => 'corrected-demand.pdf', 'version' => 2,
            'replaced_version' => 1, 'document_id' => $newVersion->id, 'replaced_document_id' => $original->id,
        ], $upload->changes['documents'][0]);
        Storage::disk('local')->assertExists([$original->path, $newVersion->path]);
    }

    public function test_token_page_shows_the_newest_demand_letter_as_the_current_file(): void
    {
        Storage::fake('local');
        [$portal, $token, $original] = $this->sentBackTokenWithDemandLetter();
        $newest = Document::create($original->only(['token_id', 'type', 'collection_key', 'mime_type', 'size', 'uploaded_by']) + [
            'version' => 2, 'original_name' => 'corrected-demand.pdf', 'path' => 'documents/tokens/'.$token->id.'/corrected-demand.pdf',
        ]);

        $response = $this->actingAs($portal)->get(route('portal.tokens.show', $token));

        $response->assertSee('src="'.route('portal.tokens.documents.preview', [$token, $newest]).'"', false)
            ->assertSee('action="'.route('portal.tokens.documents.update', [$token, $newest]).'"', false)
            ->assertDontSee('src="'.route('portal.tokens.documents.preview', [$token, $original]).'"', false)
            ->assertSee('href="'.route('portal.tokens.documents.download', [$token, $original]).'"', false);
    }

    public function test_note_is_optional_when_replacing_the_demand_letter(): void
    {
        Storage::fake('local');
        [$portal, $token, $original] = $this->sentBackTokenWithDemandLetter(['portal_notes' => 'Original application note.']);

        $response = $this->actingAs($portal)->put(route('portal.tokens.documents.update', [$token, $original]), [
            'type' => 'demand-letter', 'file' => UploadedFile::fake()->create('corrected-demand.pdf', 20, 'application/pdf'), 'portal_notes' => '',
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('documents', ['collection_key' => $original->collection_key, 'version' => 2]);
        $this->assertNull($token->fresh()->portal_notes);
        $this->assertNull(TokenActivity::where('event', TokenActivityEvent::DocumentUploaded)->sole()->note);
    }

    public function test_note_longer_than_5000_characters_is_rejected_without_storing_a_new_version(): void
    {
        Storage::fake('local');
        [$portal, $token, $original] = $this->sentBackTokenWithDemandLetter();

        $response = $this->actingAs($portal)->put(route('portal.tokens.documents.update', [$token, $original]), [
            'type' => 'demand-letter', 'file' => UploadedFile::fake()->create('corrected-demand.pdf', 20, 'application/pdf'), 'portal_notes' => str_repeat('a', 5001),
        ]);

        $response->assertSessionHasErrors(['portal_notes' => 'The note / description field must not be greater than 5000 characters.']);
        $this->assertSame([$original->id], Document::pluck('id')->all());
        $this->assertSame([$original->path], Storage::disk('local')->allFiles());
        $this->assertNull($token->fresh()->portal_notes);
        $this->assertDatabaseCount('token_activities', 0);
    }

    public function test_portal_demand_letter_replacement_must_be_a_pdf(): void
    {
        Storage::fake('local');
        [$portal, $token, $original] = $this->sentBackTokenWithDemandLetter();

        $response = $this->actingAs($portal)->put(route('portal.tokens.documents.update', [$token, $original]), [
            'type' => 'demand-letter', 'file' => UploadedFile::fake()->create('demand.png', 20, 'image/png'), 'portal_notes' => self::NOTE,
        ]);

        $response->assertSessionHasErrors(['file' => 'The file field must be a file of type: pdf.']);
        $this->assertSame([$original->id], Document::pluck('id')->all());
        $this->assertSame([$original->path], Storage::disk('local')->allFiles());
    }

    public function test_failed_replacement_refills_the_typed_note_only_in_the_submitted_form(): void
    {
        Storage::fake('local');
        [$portal, $token, $original] = $this->sentBackTokenWithDemandLetter(['portal_notes' => 'Saved note.']);
        $formKey = 'replace-document-'.$original->id;

        $response = $this->actingAs($portal)->from(route('portal.tokens.show', $token))->followingRedirects()->put(route('portal.tokens.documents.update', [$token, $original]), [
            'type' => 'demand-letter', 'form_key' => $formKey, 'portal_notes' => 'Draft explanation',
            'file' => UploadedFile::fake()->create('demand.png', 20, 'image/png'),
        ]);

        $response->assertSee('class="form-control is-invalid" id="'.$formKey.'-file"', false)
            ->assertSee('id="'.$formKey.'-notes" name="portal_notes" rows="3" maxlength="5000">Draft explanation</textarea>', false)
            ->assertSee('class="form-control" id="new-document-file"', false)
            ->assertSee('id="new-document-notes" name="portal_notes" rows="3" maxlength="5000">Saved note.</textarea>', false);
    }

    public function test_staff_uploads_cannot_overwrite_the_portal_note(): void
    {
        Storage::fake('local');
        [, $token, $original] = $this->sentBackTokenWithDemandLetter(['portal_notes' => 'Applicant note.', 'received_at' => now()]);

        $response = $this->actingAs($this->user('super-admin'))->put(route('tokens.documents.update', [$token, $original]), [
            'type' => 'demand-letter', 'file' => UploadedFile::fake()->create('staff-copy.pdf', 20, 'application/pdf'), 'portal_notes' => 'Overwritten by staff',
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('documents', ['collection_key' => $original->collection_key, 'version' => 2, 'original_name' => 'staff-copy.pdf']);
        $this->assertSame('Applicant note.', $token->fresh()->portal_notes);
        $this->assertNull(TokenActivity::where('event', TokenActivityEvent::DocumentUploaded)->sole()->note);
    }

    public function test_notes_are_escaped_on_portal_and_staff_pages(): void
    {
        Storage::fake('local');
        [$portal, $token, $original] = $this->sentBackTokenWithDemandLetter();
        $note = '<script>alert(1)</script>';
        $this->actingAs($portal)->put(route('portal.tokens.documents.update', [$token, $original]), [
            'type' => 'demand-letter', 'file' => UploadedFile::fake()->create('corrected-demand.pdf', 20, 'application/pdf'), 'portal_notes' => $note,
        ])->assertSessionHasNoErrors();
        $admin = $this->user('super-admin');

        $this->get(route('portal.tokens.show', $token))->assertSee(e($note), false)->assertDontSee($note, false);
        foreach (['tokens.show', 'tokens.modal'] as $route) {
            $this->actingAs($admin)->get(route($route, $token))->assertSee(e($note), false)->assertDontSee($note, false);
        }
        $token->update(['received_at' => now()]);
        $this->get(route('tokens.edit', $token))->assertSee(e($note), false)->assertDontSee($note, false);
    }

    /**
     * @param  array<string, mixed>  $tokenAttributes
     * @return array{User, Token, Document}
     */
    private function sentBackTokenWithDemandLetter(array $tokenAttributes = []): array
    {
        $company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $agency = Agency::create(['name' => 'Dhaka Agency', 'is_active' => true]);
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        $portal = $this->user('agency', ['agency_id' => $agency->id]);
        $token = Token::create($tokenAttributes + [
            'token_number' => 'DLS-12345678', 'company_id' => $company->id, 'agency_id' => $agency->id,
            'token_category_id' => $category->id, 'received_on' => today(), 'demanded_workers' => 10,
            'created_by' => $portal->id, 'submitted_via' => 'portal', 'file_status' => 'pending', 'boesl_status' => 'pending',
        ]);
        $path = 'documents/tokens/'.$token->id.'/original-demand.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 original');
        $original = Document::create([
            'token_id' => $token->id, 'type' => 'demand-letter', 'collection_key' => fake()->uuid(), 'version' => 1,
            'original_name' => 'original-demand.pdf', 'path' => $path, 'mime_type' => 'application/pdf', 'size' => 17,
            'uploaded_by' => $portal->id,
        ]);
        TokenFeedback::create([
            'token_id' => $token->id, 'round' => 1, 'message' => 'Please upload a signed demand letter.',
            'created_by' => $this->user('super-admin')->id,
        ]);

        return [$portal, $token, $original];
    }

    /** @param array<string, mixed> $attributes */
    private function user(string $role, array $attributes = []): User
    {
        return User::factory()->create($attributes + ['role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true]);
    }
}
