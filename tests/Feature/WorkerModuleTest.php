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
use App\Services\ApplicantWorkerSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkerModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_view_page_shows_applicant_sections_in_order_with_every_field(): void
    {
        $admin = $this->user('administrator');
        $worker = $this->worker($this->token($admin), ['ic_status' => 'received', 'ic_received_date' => '2026-11-01', 'father_name' => 'Abdul Karim', 'marital_status' => 'Married', 'salary' => 850]);

        $response = $this->actingAs($admin)->get(route('workers.show', $worker));

        $response->assertOk();
        $response->assertSeeTextInOrder(['Worker Info', 'Update Details', 'Update Tracking Status', 'Documents']);
        $response->assertDontSeeText('Applicant Info');
        // Personal/passport and employment details are not used for workers: not shown, though still stored.
        $response->assertDontSeeText('Personal and passport details');
        $response->assertDontSeeText('Employment details');
        $response->assertDontSeeText('Abdul Karim');
        $response->assertSeeTextInOrder(['BHC No.', 'Applicant Name', 'Passport No.', 'Agency Name', 'Company Name', 'Flight Date']);
        $response->assertSeeTextInOrder(['Phone Number', 'Registration No.', 'Registration Date']);
        $response->assertSeeTextInOrder(['IC Card Received', 'Received', '01 Nov 2026', 'Insurance Received']);
        $response->assertSee('href="'.route('workers.edit', $worker).'#tracking-status"', false);
        $response->assertSee('action="'.route('workers.mark-registered', $worker).'"', false);
    }

    public function test_viewer_sees_no_edit_controls(): void
    {
        $viewer = $this->user('viewer');
        $worker = $this->worker($this->token($viewer));

        $response = $this->actingAs($viewer)->get(route('workers.show', $worker));

        $response->assertOk();
        $response->assertDontSee(route('workers.edit', $worker), false);
        $response->assertDontSee(route('workers.mark-registered', $worker), false);
        $response->assertDontSee(route('documents.store', $worker), false);
    }

    public function test_edit_form_has_the_same_sections_and_every_field(): void
    {
        $admin = $this->user('administrator');
        $worker = $this->worker($this->token($admin));

        $response = $this->actingAs($admin)->get(route('workers.edit', $worker));

        $response->assertOk();
        $response->assertSeeTextInOrder(['Applicant Info', 'Update Details', 'Update Tracking Status', 'Update Info']);
        foreach (['full_name', 'passport_number', 'flight_date', 'phone', 'registration_number', 'registration_date', 'email', 'ic_status', 'ic_received_date', 'insurance_status', 'insurance_date', 'tracking_status', 'visa_status', 'flight_status', 'medical_status', 'boesl_status', 'remarks'] as $name) {
            $response->assertSee('name="'.$name.'"', false);
        }
        foreach (['father_name', 'mother_name', 'date_of_birth', 'gender', 'marital_status', 'nationality', 'national_id', 'passport_issue_date', 'passport_expiry_date', 'passport_authority', 'permanent_address', 'present_address', 'job_category', 'salary', 'contract_duration', 'demand_reference', 'worker_type', 'pre_selected'] as $name) {
            $response->assertDontSee('name="'.$name.'"', false);
        }
        $response->assertDontSeeText('Personal and passport details');
        $response->assertDontSeeText('Employment details');
        $response->assertSee('<option value="not-required"', false);
    }

    public function test_admin_saves_every_section_and_returns_to_the_view_page(): void
    {
        $admin = $this->user('administrator');
        $token = $this->token($admin);
        $worker = $this->worker($token, ['marital_status' => 'Married', 'salary' => 850, 'pre_selected' => true]);

        $response = $this->actingAs($admin)->put(route('workers.update', $worker), $this->payload($token, [
            'full_name' => 'Nur Rahman Updated',
            'passport_number' => 'ba 0123456',
            'phone' => '+8801711000000',
            'ic_status' => 'received',
            'ic_received_date' => '',
            'marital_status' => 'Single',
            'permanent_address' => 'Village, Dhaka',
            'salary' => '900.50',
            'contract_duration' => '2 years',
            'pre_selected' => '1',
        ]));

        $response->assertRedirect(route('workers.show', $worker));
        $response->assertSessionHas('success', 'Worker details updated.');
        $worker->refresh();
        $this->assertSame('Nur Rahman Updated', $worker->full_name);
        $this->assertSame('BA0123456', $worker->passport_number);
        // Hidden personal/employment fields are ignored if posted, and stored values are kept.
        $this->assertSame('Married', $worker->marital_status);
        $this->assertNull($worker->permanent_address);
        $this->assertSame('850.00', $worker->salary);
        $this->assertTrue($worker->pre_selected);
        $this->assertSame('Bangladeshi', $worker->nationality);
        $this->assertSame('received', $worker->ic_status);
        $this->assertSame(now()->toDateString(), $worker->ic_received_date->toDateString());
        $this->assertDatabaseHas('worker_status_histories', ['worker_id' => $worker->id, 'field' => 'ic_status', 'new_value' => 'received']);
    }

    public function test_validation_errors_are_shown_next_to_each_field(): void
    {
        $admin = $this->user('administrator');
        $token = $this->token($admin);
        $worker = $this->worker($token);
        $this->worker($token, ['passport_number' => 'EB9999999', 'applicant_entry_id' => 99]);

        $response = $this->actingAs($admin)->from(route('workers.edit', $worker))->followingRedirects()->put(route('workers.update', $worker), $this->payload($token, [
            'passport_number' => 'EB9999999',
            'email' => 'not-an-email',
            'ic_status' => 'lost',
        ]));

        $response->assertOk();
        $response->assertSee('id="worker-passport-number" type="text" name="passport_number"', false);
        $response->assertSee('<div class="invalid-feedback" id="worker-passport-number-error">Another worker already has this passport number.</div>', false);
        $response->assertSee('id="worker-email-error"', false);
        $response->assertSee('id="worker-ic-status-error">The selected IC card status is invalid.</div>', false);
        $this->assertSame('BA0123456', $worker->fresh()->passport_number);
    }

    public function test_worker_without_a_token_can_still_be_edited(): void
    {
        $admin = $this->user('administrator');
        $worker = $this->worker(null, ['source_bhc_no' => 'BHC-UNMATCHED', 'applicant_entry_id' => 7]);

        $response = $this->actingAs($admin)->put(route('workers.update', $worker), $this->payload(null, ['phone' => '0123']));

        $response->assertRedirect(route('workers.show', $worker));
        $this->assertSame('0123', $worker->fresh()->phone);
        $this->assertNull($worker->fresh()->token_id);
    }

    public function test_mark_registered_stamps_today_and_moves_tracking_forward(): void
    {
        $admin = $this->user('data-entry');
        $worker = $this->worker($this->token($admin));

        $this->actingAs($admin)->post(route('workers.mark-registered', $worker))
            ->assertRedirect(route('workers.show', $worker))
            ->assertSessionHas('success', 'Worker marked as registered.');

        $worker->refresh();
        $this->assertSame(now()->toDateString(), $worker->registration_date->toDateString());
        $this->assertSame('in-progress', $worker->tracking_status);
        $this->assertDatabaseHas('worker_status_histories', ['worker_id' => $worker->id, 'field' => 'tracking_status', 'new_value' => 'in-progress']);
    }

    public function test_viewer_cannot_mark_registered(): void
    {
        $viewer = $this->user('viewer');
        $worker = $this->worker($this->token($viewer));

        $this->actingAs($viewer)->post(route('workers.mark-registered', $worker))->assertForbidden();
        $this->assertNull($worker->fresh()->registration_date);
    }

    public function test_documents_can_be_replaced_viewed_and_removed_without_deleting_files(): void
    {
        Storage::fake('local');
        $admin = $this->user('administrator');
        $worker = $this->worker($this->token($admin));

        $this->actingAs($admin)->post(route('documents.store', $worker), ['type' => 'passport', 'file' => UploadedFile::fake()->create('passport.pdf', 100, 'application/pdf')])
            ->assertSessionHas('success', 'Passport copy uploaded.');
        $this->actingAs($admin)->post(route('documents.store', $worker), ['type' => 'passport', 'form_key' => 'replace-passport', 'file' => UploadedFile::fake()->image('passport.jpg')])
            ->assertSessionHas('success', 'Passport copy replaced (version 2).');

        $current = Document::where('worker_id', $worker->id)->where('version', 2)->firstOrFail();
        $page = $this->actingAs($admin)->get(route('workers.show', $worker));
        $page->assertSee('href="'.route('documents.preview', $current).'"', false);
        $page->assertSee('action="'.route('documents.destroy', [$worker, $current]).'"', false);
        $page->assertSeeText('Earlier versions (1)');

        $this->actingAs($admin)->delete(route('documents.destroy', [$worker, $current]))
            ->assertRedirect(route('workers.show', $worker).'#documents')
            ->assertSessionHas('success', 'Passport copy removed (all 2 versions).');

        $this->assertSame(0, $worker->documents()->count());
        $this->assertSame(2, Document::withTrashed()->where('worker_id', $worker->id)->count());
        foreach (Document::withTrashed()->get() as $doc) {
            Storage::disk('local')->assertExists($doc->path);
        }

        // A new upload after removal never reuses a version number.
        $this->actingAs($admin)->post(route('documents.store', $worker), ['type' => 'passport', 'file' => UploadedFile::fake()->create('passport.pdf', 100, 'application/pdf')]);
        $this->assertSame(3, $worker->documents()->first()->version);
    }

    public function test_document_upload_rejects_wrong_type_and_size_next_to_the_field(): void
    {
        Storage::fake('local');
        $admin = $this->user('administrator');
        $worker = $this->worker($this->token($admin));

        $this->actingAs($admin)->from(route('workers.show', $worker))
            ->post(route('documents.store', $worker), ['type' => 'photo', 'form_key' => 'new', 'file' => UploadedFile::fake()->create('photo.exe', 10, 'application/octet-stream')])
            ->assertSessionHasErrorsIn('documentUpload', ['file' => 'The file must be a PDF, JPG or PNG.']);
        $this->actingAs($admin)->from(route('workers.show', $worker))
            ->post(route('documents.store', $worker), ['type' => 'photo', 'form_key' => 'new', 'file' => UploadedFile::fake()->create('photo.pdf', Worker::DOCUMENT_MAX_KB + 1, 'application/pdf')])
            ->assertSessionHasErrorsIn('documentUpload', ['file' => 'The file may not be larger than 10 MB.']);

        $page = $this->actingAs($admin)->from(route('workers.show', $worker))->followingRedirects()
            ->post(route('documents.store', $worker), ['type' => 'photo', 'form_key' => 'new', 'file' => UploadedFile::fake()->create('photo.exe', 10, 'application/octet-stream')]);
        $page->assertSee('<div class="invalid-feedback">The file must be a PDF, JPG or PNG.</div>', false);
        $page->assertSee('<option value="photo" selected>Photo</option>', false);
        // Upload errors stay beside the upload field instead of in the page-wide alert.
        $page->assertDontSeeText('Please review the highlighted fields.');
        $this->assertSame(0, Document::withTrashed()->count());
    }

    public function test_only_administrators_can_remove_documents(): void
    {
        Storage::fake('local');
        $dataEntry = $this->user('data-entry');
        $worker = $this->worker($this->token($dataEntry));
        $this->actingAs($dataEntry)->post(route('documents.store', $worker), ['type' => 'visa', 'file' => UploadedFile::fake()->create('visa.pdf', 10, 'application/pdf')]);
        $document = $worker->documents()->firstOrFail();

        $this->actingAs($dataEntry)->delete(route('documents.destroy', [$worker, $document]))->assertForbidden();
        $this->assertNotSoftDeleted($document);

        $other = $this->worker($worker->token, ['passport_number' => 'EB1111111', 'applicant_entry_id' => 5]);
        $this->actingAs($this->user('administrator'))->delete(route('documents.destroy', [$other, $document]))->assertNotFound();
        $this->assertNotSoftDeleted($document);
    }

    public function test_sync_records_the_ic_received_date_and_clears_it_when_unticked(): void
    {
        $sync = app(ApplicantWorkerSyncService::class);
        $applicant = ['id' => 41, 'applicant_name' => 'Karim', 'passport_no' => 'EC1234567', 'ic_received_at' => '2026-10-05 09:00:00'];

        $sync->sync([$applicant]);
        $worker = Worker::where('applicant_entry_id', 41)->firstOrFail();
        $this->assertSame('received', $worker->ic_status);
        $this->assertSame('2026-10-05', $worker->ic_received_date->toDateString());

        $sync->sync([['ic_received_at' => null] + $applicant]);
        $worker->refresh();
        $this->assertSame('pending', $worker->ic_status);
        $this->assertNull($worker->ic_received_date);
    }

    private function payload(?Token $token, array $overrides = []): array
    {
        return $overrides + [
            'token_id' => $token?->id,
            'full_name' => 'Nur Rahman',
            'passport_number' => 'BA0123456',
            'nationality' => 'Bangladeshi',
            'tracking_status' => 'pending',
            'visa_status' => 'pending',
            'flight_status' => 'pending',
            'insurance_status' => 'pending',
            'ic_status' => 'pending',
            'medical_status' => 'pending',
            'boesl_status' => 'pending',
        ];
    }

    private function user(string $role): User
    {
        $role = Role::firstOrCreate(['name' => $role], ['label' => ucwords(str_replace('-', ' ', $role))]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function worker(?Token $token, array $attributes = []): Worker
    {
        $userId = User::query()->value('id');

        return Worker::create($attributes + [
            'token_id' => $token?->id,
            'full_name' => 'Nur Rahman',
            'passport_number' => 'BA0123456',
            'nationality' => 'Bangladeshi',
            'tracking_status' => 'pending',
            'visa_status' => 'pending',
            'flight_status' => 'pending',
            'insurance_status' => 'pending',
            'ic_status' => 'pending',
            'medical_status' => 'pending',
            'boesl_status' => 'pending',
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);
    }

    private function token(User $user): Token
    {
        $company = Company::create(['name' => 'Brunei Harbour Services']);
        $agency = Agency::create(['name' => 'Dhaka Workforce Agency']);
        $category = TokenCategory::create(['name' => 'Labour', 'code' => 'LAB', 'display_order' => 1]);

        return Token::create([
            'token_number' => 'BHC260800001',
            'bhc_number' => 'BHC-2026-001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 12,
            'approved_workers' => 8,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'active',
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
    }
}
