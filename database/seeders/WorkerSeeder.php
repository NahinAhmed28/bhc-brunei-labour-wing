<?php

namespace Database\Seeders;

use App\Models\Token;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use JsonException;
use LogicException;

class WorkerSeeder extends Seeder
{
    /**
     * Columns seeded from the data file, other than the related record references.
     *
     * @var list<string>
     */
    private const COLUMNS = [
        'applicant_entry_id', 'full_name', 'father_name', 'mother_name', 'date_of_birth', 'gender', 'nationality', 'national_id',
        'marital_status', 'phone', 'email', 'permanent_address', 'present_address', 'passport_number', 'passport_issue_date',
        'passport_expiry_date', 'passport_authority', 'job_category', 'salary', 'contract_duration', 'demand_reference', 'worker_type',
        'pre_selected', 'registration_number', 'registration_date', 'tracking_status', 'visa_status', 'flight_date', 'flight_status',
        'insurance_date', 'insurance_status', 'ic_status', 'ic_received_date', 'medical_status', 'boesl_status', 'remarks',
        'source_bhc_no', 'source_company_name', 'source_agency_name', 'applicant_entry_synced_at', 'applicant_entry_push_fields',
        'applicant_entry_push_status', 'applicant_entry_push_error', 'applicant_entry_push_attempts', 'applicant_entry_pushed_at',
        'created_at', 'updated_at', 'deleted_at',
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $administratorId = User::query()
            ->whereHas('role', fn ($query) => $query->whereIn('name', ['administrator', 'super-admin']))
            ->value('id')
            ?? throw new LogicException('Seed an administrator account before seeding workers.');

        $tokenIds = Token::withTrashed()->pluck('id', 'token_number')->all();
        $userIds = User::pluck('id', 'email')->all();

        DB::transaction(function () use ($administratorId, $tokenIds, $userIds): void {
            foreach (array_chunk($this->records(), 200) as $records) {
                Worker::upsert(
                    array_map(fn (array $record): array => array_replace(
                        array_fill_keys(self::COLUMNS, null),
                        array_intersect_key($record, array_flip(self::COLUMNS)),
                        [
                            'token_id' => isset($record['token_number'])
                                ? ($tokenIds[$record['token_number']] ?? throw new LogicException("Token [{$record['token_number']}] was not seeded."))
                                : null,
                            'created_by' => $userIds[$record['created_by_email'] ?? ''] ?? $administratorId,
                            'updated_by' => isset($record['updated_by_email']) ? ($userIds[$record['updated_by_email']] ?? $administratorId) : null,
                        ],
                    ), $records),
                    ['passport_number'],
                    array_values(array_diff([...self::COLUMNS, 'token_id', 'created_by', 'updated_by'], ['passport_number'])),
                );
            }
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws JsonException
     */
    private function records(): array
    {
        return json_decode(
            file_get_contents(database_path('seeders/data/workers.json')),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
