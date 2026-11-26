<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerChangeHistory;
use App\Services\ApplicantWorkerSyncService;
use App\Services\WorkerHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkerHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_edit_records_who_when_which_field_and_old_and_new_values(): void
    {
        $admin = $this->user('administrator', 'Rahima Admin');
        $token = $this->token($admin);
        $worker = $this->worker($token, ['phone' => '01711000000']);

        $this->actingAs($admin)->put(route('workers.update', $worker), $this->payload($token, ['phone' => '01822000000', 'visa_status' => 'processing']))
            ->assertSessionHas('success', 'Worker details updated.');

        $rows = WorkerChangeHistory::where('worker_id', $worker->id)->orderBy('field')->get();
        $this->assertSame(['phone', 'visa_status'], $rows->pluck('field')->all());
        $this->assertSame(['01711000000', 'pending'], $rows->pluck('old_value')->all());
        $this->assertSame(['01822000000', 'processing'], $rows->pluck('new_value')->all());
        $this->assertTrue($rows->every(fn ($row) => $row->user_id === $admin->id && $row->action === 'update'));
        $this->assertSame(1, $rows->pluck('audit_log_id')->unique()->count());

        $page = $this->actingAs($admin)->get(route('workers.show', $worker));
        $page->assertOk();
        $page->assertSeeTextInOrder(['Edit history', 'Edited', 'Rahima Admin']);
        $page->assertSeeTextInOrder(['Phone Number:', '01711000000', '01822000000']);
        $page->assertSeeTextInOrder(['Visa Status:', 'Pending', 'Processing']);
    }

    public function test_audit_entry_lists_the_changes_but_hides_personal_values(): void
    {
        $admin = $this->user('administrator');
        $token = $this->token($admin);
        $worker = $this->worker($token);

        $this->actingAs($admin)->put(route('workers.update', $worker), $this->payload($token, ['passport_number' => 'BZ9999999', 'full_name' => 'Nur Rahman Khan', 'medical_status' => 'cleared']));

        $audit = AuditLog::where('module', 'workers')->where('action', 'update')->sole();
        $this->assertSame($admin->id, $audit->user_id);
        $this->assertSame(['full_name' => WorkerHistoryService::HIDDEN_VALUE, 'passport_number' => WorkerHistoryService::HIDDEN_VALUE, 'medical_status' => 'pending'], $audit->old_values);
        $this->assertSame(['full_name' => WorkerHistoryService::HIDDEN_VALUE, 'passport_number' => WorkerHistoryService::HIDDEN_VALUE, 'medical_status' => 'cleared'], $audit->new_values);
        $this->assertStringNotContainsString('BZ9999999', json_encode($audit->getAttributes()));
        $this->assertStringNotContainsString('BA0123456', json_encode($audit->getAttributes()));

        // The full values stay in the worker's own history.
        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $worker->id, 'field' => 'passport_number', 'old_value' => 'BA0123456', 'new_value' => 'BZ9999999']);

        $superAdmin = $this->user('super-admin');
        $page = $this->actingAs($superAdmin)->get(route('audit.index', ['module' => 'workers']));
        $page->assertOk();
        $page->assertSeeText('Medical Status');
        $page->assertSee('href="'.route('workers.show', $worker).'#history"', false);
        $page->assertDontSeeText('BZ9999999');
        $page->assertDontSeeText('Nur Rahman Khan');
    }

    public function test_saving_without_changes_records_nothing(): void
    {
        $admin = $this->user('administrator');
        $token = $this->token($admin);
        $worker = $this->worker($token);

        $this->actingAs($admin)->put(route('workers.update', $worker), $this->payload($token))
            ->assertSessionHas('success', 'No changes to save.');

        $this->assertSame(0, WorkerChangeHistory::count());
        $this->assertSame(0, AuditLog::where('module', 'workers')->count());
    }

    public function test_validation_error_and_non_admin_edit_record_nothing(): void
    {
        $admin = $this->user('administrator');
        $viewer = $this->user('viewer');
        $token = $this->token($admin);
        $worker = $this->worker($token);

        $this->actingAs($admin)->put(route('workers.update', $worker), $this->payload($token, ['email' => 'not-an-email', 'phone' => '0199']))
            ->assertSessionHasErrors('email');
        $this->actingAs($viewer)->get(route('workers.edit', $worker))->assertForbidden();
        $this->actingAs($viewer)->put(route('workers.update', $worker), $this->payload($token, ['phone' => '0199']))->assertForbidden();

        $this->assertNull($worker->fresh()->phone);
        $this->assertSame(0, WorkerChangeHistory::count());
        $this->assertSame(0, AuditLog::where('module', 'workers')->count());
    }

    public function test_mark_registered_and_documents_appear_in_the_history(): void
    {
        Storage::fake('local');
        $admin = $this->user('administrator');
        $worker = $this->worker($this->token($admin));

        $this->actingAs($admin)->post(route('workers.mark-registered', $worker));
        $this->actingAs($admin)->post(route('documents.store', $worker), ['type' => 'passport', 'file' => UploadedFile::fake()->create('nur-rahman-passport.pdf', 10, 'application/pdf')]);
        $this->actingAs($admin)->post(route('documents.store', $worker), ['type' => 'passport', 'file' => UploadedFile::fake()->create('nur-rahman-passport.pdf', 10, 'application/pdf')]);
        $this->actingAs($admin)->delete(route('documents.destroy', [$worker, $worker->documents()->latest('version')->first()]));

        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $worker->id, 'action' => 'mark-registered', 'field' => 'registration_date', 'old_value' => null, 'new_value' => now()->toDateString()]);
        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $worker->id, 'action' => 'mark-registered', 'field' => 'tracking_status', 'old_value' => 'pending', 'new_value' => 'in-progress']);
        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $worker->id, 'action' => 'upload-document', 'field' => 'document:passport', 'old_value' => null, 'new_value' => 'v1']);
        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $worker->id, 'action' => 'replace-document', 'field' => 'document:passport', 'old_value' => 'v1', 'new_value' => 'v2']);
        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $worker->id, 'action' => 'remove-document', 'field' => 'document:passport', 'old_value' => 'v2 (+1 earlier)', 'new_value' => 'removed']);
        // File names can contain the worker's name, so the audit trail keeps type and version only.
        $this->assertStringNotContainsString('nur-rahman', AuditLog::where('module', 'documents')->get()->toJson());

        $page = $this->actingAs($admin)->get(route('workers.show', $worker));
        $page->assertSeeTextInOrder(['Document removed', 'Document replaced', 'Document uploaded', 'Marked registered']);
        $page->assertSeeText('Document: Passport copy:');
    }

    public function test_sync_changes_are_recorded_against_the_sync_user(): void
    {
        $sync = app(ApplicantWorkerSyncService::class);
        $applicant = ['id' => 77, 'applicant_name' => 'Karim Uddin', 'passport_no' => 'EC7654321', 'phone_number' => '01700000001'];

        $sync->sync([$applicant]);
        $worker = Worker::where('applicant_entry_id', 77)->firstOrFail();
        $sync->sync([['phone_number' => '01700000002'] + $applicant]);

        $syncUser = $sync->syncUser();
        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $worker->id, 'action' => 'sync-create', 'field' => 'record', 'user_id' => $syncUser->id]);
        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $worker->id, 'action' => 'sync-update', 'field' => 'phone', 'old_value' => '01700000001', 'new_value' => '01700000002', 'user_id' => $syncUser->id]);

        $audits = AuditLog::where('module', 'workers')->orderBy('id')->get();
        $this->assertSame(['sync-create', 'sync-update'], $audits->pluck('action')->all());
        $this->assertSame($syncUser->id, $audits->last()->user_id);
        $this->assertSame('Applicant Entry sync (applicant #77)', $audits->last()->reason);
        $this->assertStringNotContainsString('EC7654321', $audits->toJson());
        $this->assertStringNotContainsString('Karim', $audits->toJson());
        $this->assertStringNotContainsString('01700000002', $audits->toJson());
    }

    public function test_audit_trail_filters_by_user_action_and_date(): void
    {
        $first = $this->user('administrator', 'First Admin');
        $second = $this->user('data-entry', 'Second Clerk');
        $superAdmin = $this->user('super-admin');
        $token = $this->token($first);
        $worker = $this->worker($token);

        $this->actingAs($first)->put(route('workers.update', $worker), $this->payload($token, ['visa_status' => 'processing']));
        $this->actingAs($second)->post(route('workers.mark-registered', $worker));

        $byUser = $this->actingAs($superAdmin)->get(route('audit.index', ['user_id' => $second->id]));
        // Field names only appear in the rows (action names are also in the filter dropdown).
        $byUser->assertOk()->assertSeeText('Registration Date')->assertDontSeeText('Visa Status');

        $byAction = $this->actingAs($superAdmin)->get(route('audit.index', ['action' => 'update', 'module' => 'workers']));
        $byAction->assertSeeText('Visa Status')->assertDontSeeText('Registration Date');

        $this->actingAs($superAdmin)->get(route('audit.index', ['to_date' => now()->subDay()->toDateString()]))
            ->assertSeeText('No audit entries match these filters.');
    }

    private function user(string $role, ?string $name = null): User
    {
        $role = Role::firstOrCreate(['name' => $role], ['label' => ucwords(str_replace('-', ' ', $role))]);

        return User::factory()->create(['role_id' => $role->id] + ($name ? ['name' => $name] : []));
    }

    private function worker(?Token $token, array $attributes = []): Worker
    {
        $userId = User::query()->value('id');

        return Worker::create($attributes + $this->payload($token) + ['created_by' => $userId, 'updated_by' => $userId]);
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
