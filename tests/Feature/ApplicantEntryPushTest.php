<?php

namespace Tests\Feature;

use App\Exceptions\ApplicantEntryPushException;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Models\Worker;
use App\Services\ApplicantEntryPushService;
use App\Services\ApplicantWorkerSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApplicantEntryPushTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://ae.test/api/bhc/workers';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.applicant_entry.push_enabled' => true, 'services.applicant_entry.push_url' => self::URL, 'services.applicant_entry.push_api_key' => 'push-key', 'services.applicant_entry.push_queue' => 'default']);
        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'administrator'], ['label' => 'Administrator'])->id]);
    }

    public function test_edit_sends_only_the_changed_applicant_entry_fields(): void
    {
        $this->fakeApplicantEntry();
        $worker = $this->worker(['phone' => '01711000000']);

        $this->actingAs($this->admin)->put(route('workers.update', $worker), $this->payload(['phone' => '01822000000', 'visa_status' => 'processing', 'father_name' => 'Abdul Karim']))
            ->assertSessionHas('success', 'Worker details updated.');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::URL
            && $request->hasHeader('X-Api-Key', 'push-key')
            && $request['workers'] === [['applicant_id' => 41, 'worker_id' => $worker->id, 'fields' => ['phone_number' => '01822000000']]]);
        $worker->refresh();
        $this->assertSame('synced', $worker->applicant_entry_push_status);
        $this->assertNull($worker->applicant_entry_push_fields);
        $this->assertNotNull($worker->applicant_entry_pushed_at);

        $audit = AuditLog::where('action', 'push-applicant-entry')->sole();
        $this->assertSame('Sent to Applicant Entry (applicant #41): phone_number — updated', $audit->reason);
        $this->assertStringNotContainsString('01822000000', $audit->toJson());

        $this->actingAs($this->admin)->get(route('workers.show', $worker))->assertSeeTextInOrder(['BHC edits sent to Applicant Entry', 'Sent']);
    }

    public function test_tracking_changes_are_sent_as_dates_and_mark_registered_too(): void
    {
        $this->fakeApplicantEntry();
        $worker = $this->worker();

        $this->actingAs($this->admin)->put(route('workers.update', $worker), $this->payload(['ic_status' => 'received', 'insurance_status' => 'received', 'insurance_date' => '2026-10-02']));
        $this->actingAs($this->admin)->post(route('workers.mark-registered', $worker));

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]['workers'][0]['fields'])->all();
        $this->assertSame([
            ['ic_received_at' => now()->toDateString(), 'insurance_received_at' => '2026-10-02'],
            ['registered_at' => now()->toDateString()],
        ], $sent);
    }

    public function test_unlinked_workers_and_sync_changes_are_never_sent(): void
    {
        $this->fakeApplicantEntry();
        $unlinked = $this->worker(['applicant_entry_id' => null]);
        $this->actingAs($this->admin)->put(route('workers.update', $unlinked), $this->payload(['phone' => '01900000000']));

        app(ApplicantWorkerSyncService::class)->sync([['id' => 41, 'applicant_name' => 'Karim', 'passport_no' => 'EC1234567', 'phone_number' => '01733333333']]);

        Http::assertNothingSent();
        $this->assertNull($unlinked->fresh()->applicant_entry_push_status);
    }

    public function test_an_unsent_bhc_edit_is_not_overwritten_by_older_applicant_entry_data(): void
    {
        config(['services.applicant_entry.push_enabled' => false]);
        $sync = app(ApplicantWorkerSyncService::class);
        $applicant = ['id' => 41, 'applicant_name' => 'Karim', 'passport_no' => 'EC1234567', 'phone_number' => '01711000000'];
        $sync->sync([$applicant]);
        $worker = Worker::where('applicant_entry_id', 41)->firstOrFail();

        $this->actingAs($this->admin)->put(route('workers.update', $worker), $this->payload(['full_name' => 'Karim', 'passport_number' => 'EC1234567', 'phone' => '01822000000']));
        $this->assertSame(['phone_number'], $worker->fresh()->applicant_entry_push_fields);

        // Applicant Entry sends its older phone plus a new registration number before the BHC edit reached it.
        $result = $sync->sync([['registration_no' => 'REG-9'] + $applicant]);

        $worker->refresh();
        $this->assertSame('01822000000', $worker->phone);
        $this->assertSame('REG-9', $worker->registration_number);
        $this->assertContains('kept_pending_bhc_edit', $result['results'][0]['notes']);
    }

    public function test_unreachable_applicant_entry_stays_pending_and_a_wrong_key_fails(): void
    {
        config(['services.applicant_entry.push_enabled' => false]);
        $worker = $this->worker();
        $this->actingAs($this->admin)->put(route('workers.update', $worker), $this->payload(['phone' => '01822000000']));
        $push = app(ApplicantEntryPushService::class);
        Http::fake(['*' => Http::sequence()
            ->pushFailedConnection()
            ->push(['message' => 'Unauthorized.'], 401)
            ->push(['results' => [['applicant_id' => 41, 'status' => 'updated']], 'summary' => []])]);

        try {
            $push->send([$worker->id]);
            $this->fail('Expected the request to fail.');
        } catch (ApplicantEntryPushException $exception) {
            $this->assertTrue($exception->retryable);
        }
        $this->assertSame('pending', $worker->fresh()->applicant_entry_push_status);

        try {
            $push->send([$worker->id]);
        } catch (ApplicantEntryPushException $exception) {
            $this->assertFalse($exception->retryable);
        }
        $worker->refresh();
        $this->assertSame('failed', $worker->applicant_entry_push_status);
        $this->assertSame('http_401', $worker->applicant_entry_push_error);
        $this->assertSame(['phone_number'], $worker->applicant_entry_push_fields);

        // After fixing the key, the command resends what is still waiting.
        $this->artisan('workers:applicant-entry-push', ['--failed' => true, '--now' => true])->assertSuccessful();
        $this->assertSame('synced', $worker->fresh()->applicant_entry_push_status);
    }

    public function test_a_row_applicant_entry_rejects_is_marked_failed_with_its_reason(): void
    {
        Http::fake(['*' => Http::response(['results' => [['applicant_id' => 41, 'status' => 'skipped', 'reason' => 'linked_to_worker:7']], 'summary' => []])]);
        $worker = $this->worker();

        $this->actingAs($this->admin)->put(route('workers.update', $worker), $this->payload(['phone' => '01822000000']));

        $worker->refresh();
        $this->assertSame('failed', $worker->applicant_entry_push_status);
        $this->assertSame('applicant_entry_skipped:linked_to_worker:7', $worker->applicant_entry_push_error);
        $this->actingAs($this->admin)->get(route('workers.show', $worker))->assertSeeText('Not sent');
    }

    private function fakeApplicantEntry(): void
    {
        Http::fake(['*' => fn (Request $request) => Http::response([
            'results' => collect($request['workers'])->map(fn (array $item) => ['applicant_id' => $item['applicant_id'], 'status' => 'updated'])->all(),
            'summary' => ['received' => count($request['workers'])],
        ])]);
    }

    private function worker(array $attributes = []): Worker
    {
        return Worker::create($attributes + ['applicant_entry_id' => 41] + $this->payload() + ['created_by' => $this->admin->id, 'updated_by' => $this->admin->id]);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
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
}
