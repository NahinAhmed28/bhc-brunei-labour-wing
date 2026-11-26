<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerStatusHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicantSyncApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://localhost/api/applicant-entry/workers';

    private const KEY = 'test-sync-key-0123456789abcdef';

    private User $admin;

    private Company $company;

    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.applicant_entry.api_key' => self::KEY]);
        $this->admin = User::factory()->create(['role_id' => Role::create(['name' => 'super-admin', 'label' => 'Super Administrator'])->id]);
        $this->company = Company::create(['name' => 'Brunei Harbour Services']);
        $this->agency = Agency::create(['name' => 'Dhaka Workforce Agency']);
    }

    public function test_missing_api_key_is_rejected(): void
    {
        $this->postJson(self::URL, $this->applicant(1))->assertUnauthorized();
        $this->assertSame(0, Worker::count());
    }

    public function test_wrong_api_key_is_rejected(): void
    {
        $this->withHeaders(['X-Api-Key' => 'wrong'])->postJson(self::URL, $this->applicant(1))->assertUnauthorized();
        $this->assertSame(0, Worker::count());
    }

    public function test_plain_http_is_rejected_even_with_the_right_key(): void
    {
        $this->withHeaders(['X-Api-Key' => self::KEY])->postJson('http://localhost/api/applicant-entry/workers', $this->applicant(1))->assertForbidden();
        $this->assertSame(0, Worker::count());
    }

    public function test_endpoint_is_disabled_when_no_key_is_configured(): void
    {
        config(['services.applicant_entry.api_key' => '']);
        $this->withHeaders(['X-Api-Key' => ''])->postJson(self::URL, $this->applicant(1))->assertStatus(503);
    }

    public function test_single_applicant_creates_a_worker_linked_to_its_token(): void
    {
        $token = $this->token('209/2025', 'DLS');

        $this->send($this->applicant(7, ['bhc_no' => 'BHC/209/2025; 20/03/2025', 'phone_number' => '01711000000']))
            ->assertOk()
            ->assertJsonPath('summary.created', 1)
            ->assertJsonPath('results.0.status', 'created')
            ->assertJsonPath('results.0.token_linked', true);

        $worker = Worker::sole();
        $this->assertSame(7, $worker->applicant_entry_id);
        $this->assertSame($token->id, $worker->token_id);
        $this->assertSame('BA0000007', $worker->passport_number);
        $this->assertSame('01711000000', $worker->phone);
        // Stored without the appended date.
        $this->assertSame('BHC/209/2025', $worker->source_bhc_no);
        $this->assertSame('2026-03-01', $worker->flight_date->toDateString());
        $this->assertSame('pending', $worker->tracking_status);
        $this->assertNotNull($worker->applicant_entry_synced_at);

        $syncUser = User::findOrFail($worker->created_by);
        $this->assertFalse((bool) $syncUser->is_active, 'Sync user must not be able to log in.');
    }

    public function test_batch_reports_invalid_rows_without_rejecting_the_rest(): void
    {
        $payload = ['applicants' => [$this->applicant(1), $this->applicant(2), ['id' => 3, 'passport_no' => 'X'], $this->applicant(4)]];

        $response = $this->send($payload)->assertOk()
            ->assertJsonPath('summary.received', 4)
            ->assertJsonPath('summary.created', 3)
            ->assertJsonPath('summary.skipped', 1)
            ->assertJsonPath('results.2.status', 'skipped')
            ->assertJsonPath('results.2.reason', 'invalid_fields:applicant_name');

        $this->assertStringNotContainsString('Worker Number', json_encode($response->json('results.2')));
        $this->assertSame(3, Worker::count());
    }

    public function test_large_batch_is_accepted_up_to_the_limit_and_rejected_above_it(): void
    {
        config(['services.applicant_entry.max_batch' => 150]);
        $items = array_map(fn (int $id): array => $this->applicant($id), range(1, 150));

        $this->send(['applicants' => $items])->assertOk()->assertJsonPath('summary.created', 150);
        $this->assertSame(150, Worker::count());

        $items[] = $this->applicant(151);
        $this->send(['applicants' => $items])->assertUnprocessable();
        $this->assertSame(150, Worker::count());
    }

    public function test_sending_the_same_record_twice_does_not_create_a_duplicate(): void
    {
        $this->send($this->applicant(5))->assertJsonPath('results.0.status', 'created');
        $this->send($this->applicant(5))->assertJsonPath('results.0.status', 'unchanged');
        $this->send(['applicants' => [$this->applicant(5), $this->applicant(5)]])->assertJsonPath('summary.unchanged', 2);

        $this->assertSame(1, Worker::count());
    }

    public function test_resending_an_unchanged_record_does_not_mark_the_worker_as_edited(): void
    {
        $this->send($this->applicant(5))->assertJsonPath('results.0.status', 'created');
        $updatedAt = Worker::sole()->updated_at;

        $this->travel(2)->hours();
        $this->send($this->applicant(5))->assertJsonPath('results.0.status', 'unchanged');

        $worker = Worker::sole();
        $this->assertTrue($worker->updated_at->equalTo($updatedAt));
        $this->assertTrue($worker->applicant_entry_synced_at->greaterThan($updatedAt));
    }

    public function test_edit_updates_only_applicant_entry_fields_and_records_status_history(): void
    {
        $this->send($this->applicant(9));
        $worker = Worker::sole();
        $staffToken = $this->token('999/2026', 'VA');
        $worker->update(['father_name' => 'Kept By BHC', 'visa_status' => 'processing', 'token_id' => $staffToken->id, 'phone' => '0170000000']);

        $this->send($this->applicant(9, [
            'applicant_name' => 'Worker Renamed',
            'bhc_no' => '209/2025',
            'phone_number' => null,
            'registered_at' => '2026-02-01 10:00:00',
            'ic_received_at' => '2026-02-10 10:00:00',
            'status' => 'ic_received',
        ]))->assertJsonPath('results.0.status', 'updated');

        $worker->refresh();
        $this->assertSame('Worker Renamed', $worker->full_name);
        $this->assertSame('received', $worker->ic_status);
        $this->assertSame('in-progress', $worker->tracking_status);
        $this->assertSame('2026-02-01', $worker->registration_date->toDateString());
        $this->assertSame('Kept By BHC', $worker->father_name, 'BHC-only fields are never overwritten.');
        $this->assertSame('processing', $worker->visa_status);
        $this->assertSame($staffToken->id, $worker->token_id, 'A token set in BHC is never replaced.');
        $this->assertSame('0170000000', $worker->phone, 'An empty source value never erases BHC data.');
        $this->assertSame(['ic_status', 'tracking_status'], WorkerStatusHistory::where('worker_id', $worker->id)->orderBy('field')->pluck('field')->all());

        // Unticking IC in Applicant Entry moves the linked worker back to pending.
        $this->send($this->applicant(9, ['applicant_name' => 'Worker Renamed', 'registered_at' => '2026-02-01 10:00:00']));
        $this->assertSame('pending', $worker->refresh()->ic_status);
    }

    public function test_existing_unlinked_worker_with_the_same_passport_is_adopted_in_place(): void
    {
        $token = $this->token('100/2026', 'DLS');
        $existing = Worker::create(['token_id' => $token->id, 'full_name' => 'Old Name', 'passport_number' => 'BA0000003', 'ic_status' => 'received', 'created_by' => $this->admin->id]);

        $this->send($this->applicant(3, ['passport_no' => ' ba0000003 ', 'bhc_no' => '19A']))
            ->assertJsonPath('results.0.status', 'updated')
            ->assertJsonPath('results.0.worker_id', $existing->id);

        $existing->refresh();
        $this->assertSame(1, Worker::count());
        $this->assertSame(3, $existing->applicant_entry_id);
        $this->assertSame($token->id, $existing->token_id);
        $this->assertSame('received', $existing->ic_status, 'Adopting an existing worker never moves a status backwards.');
    }

    public function test_passport_already_linked_to_another_applicant_is_skipped(): void
    {
        $this->send($this->applicant(1, ['passport_no' => 'EE1234567']));

        $this->send($this->applicant(2, ['passport_no' => 'EE1234567']))
            ->assertJsonPath('results.0.status', 'skipped')
            ->assertJsonPath('results.0.reason', 'passport_linked_to_applicant:1');

        $this->assertSame(1, Worker::count());
    }

    public function test_soft_deleted_workers_are_neither_restored_nor_duplicated(): void
    {
        $this->send($this->applicant(4));
        Worker::sole()->delete();

        $this->send($this->applicant(4))->assertJsonPath('results.0.reason', 'worker_deleted_in_bhc');
        $this->assertSame(0, Worker::count());
        $this->assertSame(1, Worker::withTrashed()->count());
    }

    public function test_unmatched_reference_creates_an_unlinked_worker_that_the_pages_can_show(): void
    {
        $this->send($this->applicant(11, ['bhc_no' => '19A', 'flight_date' => '1970-01-01']))
            ->assertJsonPath('results.0.token_linked', false)
            ->assertJsonPath('results.0.notes', ['flight_date_ignored']);

        $worker = Worker::sole();
        $this->assertNull($worker->token_id);
        $this->assertNull($worker->flight_date);

        $this->actingAs($this->admin)->get(route('workers.index'))->assertOk()->assertSeeText('Not linked')->assertSeeText('Dhaka Workforce Agency');
        $this->actingAs($this->admin)->get(route('workers.show', $worker))->assertOk()->assertSeeText('Brunei Harbour Services');
        $this->actingAs($this->admin)->get(route('reports.workers', 'excel'))->assertOk()->assertSee('19A');
    }

    public function test_a_bhc_file_with_several_tokens_links_to_the_demand_letter_token(): void
    {
        $this->token('260/2026', 'VA');
        $demand = $this->token('260/2026', 'DLS');

        $this->send($this->applicant(12, ['bhc_no' => 'BHC-260/26']))->assertJsonPath('results.0.token_linked', true);

        $this->assertSame($demand->id, Worker::sole()->token_id);
    }

    public function test_sync_never_deletes_workers_that_are_not_in_the_request(): void
    {
        $other = Worker::create(['token_id' => $this->token('1/2026', 'DLS')->id, 'full_name' => 'BHC Only', 'passport_number' => 'ZZ9999999', 'created_by' => $this->admin->id]);

        $this->send(['applicants' => [$this->applicant(1), $this->applicant(2)]]);

        $this->assertNotNull($other->fresh());
        $this->assertSame(3, Worker::count());
    }

    private function send(array $payload)
    {
        return $this->withHeaders(['X-Api-Key' => self::KEY])->postJson(self::URL, $payload);
    }

    private function applicant(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'applicant_name' => 'Worker Number '.$id,
            'passport_no' => sprintf('BA%07d', $id),
            'bhc_no' => 'unmatched',
            'agency_name' => 'Dhaka Workforce Agency',
            'company_name' => 'Brunei Harbour Services',
            'flight_date' => '2026-03-01',
            'status' => 'sent_to_bhc',
            'phone_number' => null,
            'registration_no' => null,
            'registered_at' => null,
            'ic_received_at' => null,
            'insurance_received_at' => null,
            'created_at' => '2026-01-15 09:00:00',
        ], $overrides);
    }

    private function token(string $bhcNumber, string $categoryCode): Token
    {
        $category = TokenCategory::firstOrCreate(['code' => $categoryCode], ['name' => 'Category '.$categoryCode, 'display_order' => 1]);

        return Token::create([
            'token_number' => 'T-'.$bhcNumber.'-'.$categoryCode,
            'bhc_number' => $bhcNumber,
            'token_category_id' => $category->id,
            'company_id' => $this->company->id,
            'agency_id' => $this->agency->id,
            'received_on' => '2026-01-01',
            'demanded_workers' => 10,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'active',
            'created_by' => $this->admin->id,
        ]);
    }
}
