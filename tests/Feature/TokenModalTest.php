<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Document;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_token_list_renders_one_modal_and_keeps_actions_independent(): void
    {
        [$administrator, $token] = $this->createToken();

        $response = $this->actingAs($administrator)->get(route('tokens.index'));

        $response->assertSee('class="token-row"', false);
        $response->assertSee('class="card mb-4 token-register-card"', false);
        $response->assertSee('href="'.asset('assets/css/token-list.css').'"', false);
        $response->assertSee('class="token-column-label"', false);
        $response->assertSee('scope="col"', false);
        $response->assertSee('class="token-action token-action-view"', false);
        $response->assertSee('class="token-action token-action-edit"', false);
        $response->assertSee('data-token-modal-url="'.route('tokens.modal', $token).'"', false);
        // The worker roster is reached from the View pop-up, not from the list.
        $response->assertDontSee('data-token-modal-url="'.route('tokens.workers.modal', $token).'"', false);
        $response->assertDontSee('token-workers-button', false);
        $response->assertDontSee('token-action-workers', false);
        $response->assertSee('aria-controls="tokenDetailsModal"', false);
        $response->assertSee('href="'.route('tokens.edit', $token).'"', false);
        $response->assertDontSee('href="'.route('tokens.show', $token).'"', false);
        $this->assertSame(1, substr_count($response->getContent(), 'id="tokenDetailsModal"'));
    }

    public function test_modal_renders_complete_token_details_and_uploaded_document_previews(): void
    {
        [$administrator, $token] = $this->createToken();
        $confirmationLetter = Document::create([
            'token_id' => $token->id,
            'type' => 'confirmation-letter',
            'collection_key' => '11111111-1111-4111-8111-111111111111',
            'version' => 1,
            'original_name' => 'confirmation.pdf',
            'path' => 'documents/tokens/'.$token->id.'/confirmation.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $administrator->id,
        ]);
        $secondConfirmationLetter = Document::create([
            'token_id' => $token->id,
            'type' => 'confirmation-letter',
            'collection_key' => '22222222-2222-4222-8222-222222222222',
            'version' => 1,
            'original_name' => 'second-confirmation.pdf',
            'path' => 'documents/tokens/'.$token->id.'/second-confirmation.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $administrator->id,
        ]);
        $demandLetter = Document::create([
            'token_id' => $token->id,
            'type' => 'demand-letter',
            'version' => 1,
            'original_name' => 'demand-letter.png',
            'path' => 'documents/tokens/'.$token->id.'/demand-letter.png',
            'mime_type' => 'image/png',
            'size' => 2048,
            'uploaded_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->get(route('tokens.modal', $token));

        $response->assertSeeText($token->token_number);
        $response->assertSeeText('Brunei Harbour Services');
        $response->assertSeeText('Submission details');
        $response->assertSeeText('Processing details');
        $response->assertSeeText('Workers');
        $response->assertSeeText('File transfer history');
        $response->assertSeeText('Documents');
        $response->assertSeeText('Document previews');
        $response->assertSee('aria-label="Visa Attestation document previews"', false);
        $response->assertSeeText('Confirmation Letter');
        $response->assertSeeText('Demand Letter');
        $response->assertSeeText('Record information');
        $response->assertDontSeeText('Amount');
        $response->assertDontSeeText('Receipt number');
        $response->assertDontSee('enctype="multipart/form-data"', false);
        $response->assertDontSee('type="file"', false);
        $response->assertDontSee('action="'.route('tokens.documents.store', $token).'"', false);
        $response->assertDontSee('action="'.route('tokens.documents.update', [$token, $confirmationLetter]).'"', false);
        $response->assertSee('src="'.route('documents.preview', $confirmationLetter).'"', false);
        $response->assertSee('src="'.route('documents.preview', $secondConfirmationLetter).'"', false);
        $response->assertSee('src="'.route('documents.preview', $demandLetter).'"', false);
        $response->assertSee(
            'href="'.route('tokens.pdf', $token).'" target="_blank" rel="noopener"',
            false,
        );
        $response->assertSeeText('View PDF');
        $response->assertDontSeeText('PDF preview');
    }

    public function test_worker_roster_modal_links_worker_names_to_their_details(): void
    {
        [$administrator, $token] = $this->createToken();
        $worker = Worker::create([
            'token_id' => $token->id,
            'full_name' => 'Nur Rahman',
            'passport_number' => 'BA0123456',
            'registration_number' => 'REG-1001',
            'created_by' => $administrator->id,
            'updated_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->get(route('tokens.workers.modal', $token));

        $response->assertOk();
        $response->assertSeeText('Worker roster');
        $response->assertSeeText($token->token_number);
        $response->assertSeeText($worker->full_name);
        $response->assertSee('href="'.route('workers.show', $worker).'"', false);
    }

    public function test_modal_workers_section_links_to_the_worker_list_for_this_token(): void
    {
        [$administrator, $token] = $this->createToken();
        foreach (['Nur Rahman' => '2026-09-01', 'Abdul Karim' => null] as $name => $registered) {
            Worker::create([
                'token_id' => $token->id,
                'full_name' => $name,
                'passport_number' => 'BA'.crc32($name),
                'registration_date' => $registered,
                'ic_status' => 'received',
                'created_by' => $administrator->id,
                'updated_by' => $administrator->id,
            ]);
        }

        $response = $this->actingAs($administrator)->get(route('tokens.modal', $token));

        $response->assertOk();
        $response->assertSee('href="'.route('workers.index', ['token' => $token->id]).'"', false);
        $response->assertSee('href="'.e(route('workers.index', ['token' => $token->id, 'registered' => 'yes'])).'"', false);
        $response->assertSee('href="'.e(route('workers.index', ['token' => $token->id, 'ic' => 'yes'])).'"', false);
        $response->assertSeeText('Open in Workers List');
        $response->assertSeeText('of 8 approved');
        // Names are not listed in the pop-up; they are on the filtered Workers List.
        $response->assertDontSeeText('Nur Rahman');
        $response->assertDontSee('data-token-modal-url="'.route('tokens.workers.modal', $token).'"', false);
    }

    public function test_worker_list_filtered_by_token_shows_only_that_tokens_workers(): void
    {
        [$administrator, $token] = $this->createToken();
        $otherToken = Token::create($token->only([
            'token_category_id', 'company_id', 'agency_id', 'received_on', 'boesl_status', 'visa_status', 'file_status', 'created_by', 'updated_by',
        ]) + ['token_number' => 'BHC260800002']);
        $mine = Worker::create(['token_id' => $token->id, 'full_name' => 'Nur Rahman', 'passport_number' => 'BA0000001', 'created_by' => $administrator->id, 'updated_by' => $administrator->id]);
        $other = Worker::create(['token_id' => $otherToken->id, 'full_name' => 'Hasan Ali', 'passport_number' => 'BA0000002', 'created_by' => $administrator->id, 'updated_by' => $administrator->id]);
        $unlinked = Worker::create(['full_name' => 'Rafiq Uddin', 'passport_number' => 'BA0000003', 'created_by' => $administrator->id, 'updated_by' => $administrator->id]);

        $response = $this->actingAs($administrator)->get(route('workers.index', ['token' => $token->id]));

        $response->assertOk();
        $response->assertSeeText($mine->full_name);
        $response->assertDontSeeText($other->full_name);
        $response->assertDontSeeText($unlinked->full_name);
        $response->assertSeeText('Showing only the workers under token');
        $response->assertSee('name="token" value="'.$token->id.'"', false);

        $live = $this->actingAs($administrator)->getJson(route('workers.index', ['token' => $token->id, 'q' => 'Hasan']));
        $live->assertOk();
        $this->assertStringNotContainsString($other->full_name, $live->json('html'));

        $all = $this->actingAs($administrator)->get(route('workers.index'));
        $all->assertSeeText($other->full_name);
        $all->assertDontSeeText('Showing only the workers under token');

        $this->actingAs($administrator)->getJson(route('workers.index', ['token' => 999999]))->assertStatus(422);
    }

    /**
     * @return array{User, Token}
     */
    private function createToken(): array
    {
        $role = Role::create(['name' => 'super-admin', 'label' => 'Super Administrator']);
        $administrator = User::factory()->create(['role_id' => $role->id]);
        $company = Company::create(['name' => 'Brunei Harbour Services']);
        $agency = Agency::create(['name' => 'Dhaka Workforce Agency']);
        $category = TokenCategory::create(['name' => 'Visa Attestation', 'code' => 'VA', 'display_order' => 1]);
        $token = Token::create([
            'token_number' => 'BHC260800001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 12,
            'approved_workers' => 8,
            'amount' => 125.50,
            'receipt_number' => 'REC1001',
            'boesl_status' => 'pending',
            'visa_status' => 'processing',
            'file_status' => 'pending',
            'created_by' => $administrator->id,
            'updated_by' => $administrator->id,
        ]);

        return [$administrator, $token];
    }
}
