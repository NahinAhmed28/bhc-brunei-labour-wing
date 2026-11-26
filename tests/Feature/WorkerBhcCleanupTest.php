<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerChangeHistory;
use App\Services\ApplicantWorkerSyncService;
use App\Services\BhcReferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkerBhcCleanupTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('references')]
    public function test_the_date_after_a_bhc_number_is_removed(string $stored, string $expected): void
    {
        $this->assertSame($expected, BhcReferenceService::withoutDate($stored));
    }

    public static function references(): array
    {
        return [
            'semicolon' => ['071/26;03/02/2026', '071/26'],
            'colon' => ['661/25:07/11/2025', '661/25'],
            'semicolon and space' => ['BHC/412/2025; 04/07/2025', 'BHC/412/2025'],
            'line break' => ["BHC-286/2024\n14/11/2025", 'BHC-286/2024'],
            'semicolon and line break' => ["BHC-119/2025;\n26/02/2025", 'BHC-119/2025'],
            'prefix and space' => ['BHC: 156/2026 13/3/2026', 'BHC: 156/2026'],
            'quoted' => ['"BHC-473/2025; 30/07/2025"', 'BHC-473/2025'],
            'quoted with trailing space' => ['"BHC/25/2024; 23/04/2024 "', 'BHC/25/2024'],
            'date label' => ['BHC-218/2026 DATE: 10/4/2026', 'BHC-218/2026'],
            'garbled is left alone' => ['457;25/24/07/2025', '457;25/24/07/2025'],
            'no date' => ['209/2025', '209/2025'],
            'only a date' => ['03/02/2026', '03/02/2026'],
            'several numbers' => ['BHC-157, 58, 59/25', 'BHC-157, 58, 59/25'],
            'placeholder' => ['1A', '1A'],
        ];
    }

    public function test_cleanup_dry_run_changes_nothing_and_apply_cleans_links_and_records_history(): void
    {
        $user = User::factory()->create(['role_id' => Role::create(['name' => 'super-admin', 'label' => 'Super Admin'])->id]);
        $token = $this->token($user, '71/2026');
        $toLink = $this->worker(['source_bhc_no' => '071/26;03/02/2026', 'passport_number' => 'AA0000001']);
        $alreadyLinked = $this->worker(['source_bhc_no' => '661/25:07/11/2025', 'token_id' => $token->id, 'passport_number' => 'AA0000002']);
        $untouched = $this->worker(['source_bhc_no' => '1A', 'passport_number' => 'AA0000003']);

        $this->artisan('workers:clean-bhc-numbers')->assertSuccessful();
        $this->assertSame('071/26;03/02/2026', $toLink->fresh()->source_bhc_no);
        $this->assertNull($toLink->fresh()->token_id);
        $this->assertSame(0, WorkerChangeHistory::count());

        $this->artisan('workers:clean-bhc-numbers', ['--apply' => true])->assertSuccessful();

        $this->assertSame('071/26', $toLink->fresh()->source_bhc_no);
        $this->assertSame($token->id, $toLink->fresh()->token_id);
        $this->assertSame('661/25', $alreadyLinked->fresh()->source_bhc_no);
        $this->assertSame('1A', $untouched->fresh()->source_bhc_no);
        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $toLink->id, 'action' => 'bhc-cleanup', 'field' => 'source_bhc_no', 'old_value' => '071/26;03/02/2026', 'new_value' => '071/26']);
        $this->assertDatabaseHas('worker_change_histories', ['worker_id' => $toLink->id, 'action' => 'bhc-cleanup', 'field' => 'token_id', 'old_value' => null, 'new_value' => (string) $token->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'bhc-cleanup', 'record_id' => (string) $toLink->id, 'reason' => 'BHC No. cleanup: date removed; token linked by BHC No.']);

        // Running it again finds nothing left to do.
        $this->artisan('workers:clean-bhc-numbers', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, WorkerChangeHistory::where('worker_id', $toLink->id)->where('field', 'source_bhc_no')->count());
    }

    public function test_applicant_entry_sync_stores_the_bhc_number_without_the_date_and_links_colon_numbers(): void
    {
        $user = User::factory()->create();
        $token = $this->token($user, 'BHC-661/2025');

        app(ApplicantWorkerSyncService::class)->sync([['id' => 5, 'applicant_name' => 'Karim', 'passport_no' => 'EC1234567', 'bhc_no' => '661/25:07/11/2025']]);

        $worker = Worker::where('applicant_entry_id', 5)->sole();
        $this->assertSame('661/25', $worker->source_bhc_no);
        $this->assertSame($token->id, $worker->token_id);
    }

    private function worker(array $attributes): Worker
    {
        $userId = User::query()->value('id');

        return Worker::create($attributes + [
            'full_name' => 'Nur Rahman', 'nationality' => 'Bangladeshi', 'tracking_status' => 'pending', 'visa_status' => 'pending',
            'flight_status' => 'pending', 'insurance_status' => 'pending', 'ic_status' => 'pending', 'medical_status' => 'pending',
            'boesl_status' => 'pending', 'created_by' => $userId, 'updated_by' => $userId,
        ]);
    }

    private function token(User $user, string $bhcNumber): Token
    {
        return Token::create([
            'token_number' => 'DL-'.random_int(10000, 99999), 'bhc_number' => $bhcNumber,
            'token_category_id' => TokenCategory::firstOrCreate(['code' => 'DLS'], ['name' => 'Demand Letter Submission'])->id,
            'company_id' => Company::create(['name' => 'Brunei Harbour Services '.random_int(1, 9999)])->id,
            'agency_id' => Agency::create(['name' => 'Dhaka Workforce Agency '.random_int(1, 9999)])->id,
            'received_on' => '2026-08-30', 'demanded_workers' => 12, 'boesl_status' => 'pending', 'visa_status' => 'pending',
            'file_status' => 'active', 'created_by' => $user->id, 'updated_by' => $user->id,
        ]);
    }
}
