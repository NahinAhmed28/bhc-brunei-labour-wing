<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkerModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_modal_shows_the_worker_details_documents_and_recent_edits(): void
    {
        $admin = $this->user('administrator');
        $worker = $this->worker($admin, ['phone' => '01711000000', 'ic_status' => 'received', 'ic_received_date' => '2026-11-01', 'remarks' => 'Waiting for flight']);
        $this->actingAs($admin)->put(route('workers.update', $worker), ['token_id' => $worker->token_id, 'full_name' => 'Nur Rahman', 'passport_number' => 'BA0123456', 'phone' => '01822000000', 'tracking_status' => 'pending', 'visa_status' => 'processing', 'flight_status' => 'pending', 'insurance_status' => 'pending', 'ic_status' => 'received', 'ic_received_date' => '2026-11-01', 'medical_status' => 'pending', 'boesl_status' => 'pending', 'remarks' => 'Waiting for flight']);

        $response = $this->actingAs($admin)->get(route('workers.modal', $worker));

        $response->assertOk();
        $response->assertDontSee('<html', false);
        $response->assertSeeTextInOrder(['Worker details', 'Nur Rahman', 'Worker Info', 'BHC No.', 'BHC-2026-001', 'Update Details', '01822000000', 'Tracking Status', 'IC Card Received', 'Received', '01 Nov 2026', 'Visa Status', 'Processing']);
        $response->assertSeeText('Waiting for flight');
        // Token number is a link to the token (new tab) in the header and in Worker Info.
        $this->assertSame(2, substr_count($response->getContent(), 'href="'.route('tokens.show', $worker->token).'" target="_blank"'));
        $response->assertSeeTextInOrder(['Documents', 'No documents uploaded.', 'Recent edits', 'Edited']);
        $response->assertSee('href="'.route('workers.show', $worker).'"', false);
        $response->assertSee('href="'.route('workers.edit', $worker).'"', false);
    }

    public function test_viewer_gets_the_modal_without_an_edit_button(): void
    {
        $viewer = $this->user('viewer');
        $worker = $this->worker($viewer);

        $response = $this->actingAs($viewer)->get(route('workers.modal', $worker));

        $response->assertOk()->assertSeeText('Open full page');
        $response->assertDontSee(route('workers.edit', $worker), false);
    }

    public function test_modal_needs_a_signed_in_user(): void
    {
        $worker = $this->worker($this->user('administrator'));

        $this->get(route('workers.modal', $worker))->assertRedirect();
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role], ['label' => ucfirst($role)])->id]);
    }

    private function worker(User $user, array $attributes = []): Worker
    {
        $token = Token::create([
            'token_number' => 'BHC260800001', 'bhc_number' => 'BHC-2026-001',
            'token_category_id' => TokenCategory::create(['name' => 'Labour', 'code' => 'LAB', 'display_order' => 1])->id,
            'company_id' => Company::create(['name' => 'Brunei Harbour Services'])->id,
            'agency_id' => Agency::create(['name' => 'Dhaka Workforce Agency'])->id,
            'received_on' => '2026-08-30', 'demanded_workers' => 12, 'approved_workers' => 8, 'boesl_status' => 'pending', 'visa_status' => 'pending',
            'file_status' => 'active', 'created_by' => $user->id, 'updated_by' => $user->id,
        ]);

        return Worker::create($attributes + [
            'token_id' => $token->id, 'full_name' => 'Nur Rahman', 'passport_number' => 'BA0123456', 'nationality' => 'Bangladeshi',
            'tracking_status' => 'pending', 'visa_status' => 'pending', 'flight_status' => 'pending', 'insurance_status' => 'pending',
            'ic_status' => 'pending', 'medical_status' => 'pending', 'boesl_status' => 'pending', 'created_by' => $user->id, 'updated_by' => $user->id,
        ]);
    }
}
