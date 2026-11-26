<?php

namespace Database\Seeders;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Desk;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use JsonException;
use LogicException;

class TokenSeeder extends Seeder
{
    /**
     * Columns seeded from the data file, other than the related record references.
     *
     * @var list<string>
     */
    private const COLUMNS = [
        'token_number', 'agent_name', 'received_on', 'demanded_workers', 'required_visa_attestation', 'required_worker_changes',
        'approved_workers', 'pre_selected', 'amount', 'receipt_number', 'bhc_number', 'boesl_status', 'boesl_date', 'received_by',
        'site_visit_required', 'site_visit_date', 'site_visit_by', 'visa_status', 'file_status', 'remarks', 'cancelled_at',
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
            ?? throw new LogicException('Seed an administrator account before seeding tokens.');

        $companyIds = Company::withTrashed()->pluck('id', 'name')->all();
        $agencyIds = Agency::withTrashed()->pluck('id', 'name')->all();
        $categoryIds = TokenCategory::pluck('id', 'code')->all();
        $deskIds = Desk::pluck('id', 'code')->all();
        $userIds = User::pluck('id', 'email')->all();

        DB::transaction(function () use ($administratorId, $companyIds, $agencyIds, $categoryIds, $deskIds, $userIds): void {
            $existingTokenIds = Token::withTrashed()->pluck('id', 'token_number')->all();
            $newTokens = [];

            foreach ($this->records() as $record) {
                $token = array_replace(
                    array_fill_keys(self::COLUMNS, null),
                    array_intersect_key($record, array_flip(self::COLUMNS)),
                    [
                        'token_category_id' => $categoryIds[$record['category_code']]
                            ?? throw new LogicException("Token category [{$record['category_code']}] was not seeded."),
                        'company_id' => $companyIds[$record['company_name']]
                            ?? throw new LogicException("Company [{$record['company_name']}] was not seeded."),
                        'agency_id' => $agencyIds[$record['agency_name']]
                            ?? throw new LogicException("Agency [{$record['agency_name']}] was not seeded."),
                        'current_desk_id' => isset($record['current_desk_code']) ? ($deskIds[$record['current_desk_code']] ?? null) : null,
                        'current_holder_id' => isset($record['current_holder_email']) ? ($userIds[$record['current_holder_email']] ?? null) : null,
                        'created_by' => $userIds[$record['created_by_email'] ?? ''] ?? $administratorId,
                        'updated_by' => isset($record['updated_by_email']) ? ($userIds[$record['updated_by_email']] ?? $administratorId) : null,
                    ],
                );

                if (isset($existingTokenIds[$token['token_number']])) {
                    Token::withTrashed()->whereKey($existingTokenIds[$token['token_number']])->toBase()->update($token);

                    continue;
                }

                $newTokens[] = $token;
            }

            foreach (array_chunk($newTokens, 200) as $tokens) {
                Token::insert($tokens);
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
            file_get_contents(database_path('seeders/data/tokens.json')),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
