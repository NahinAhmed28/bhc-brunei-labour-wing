<?php

namespace Database\Seeders;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Database\Seeder;
use JsonException;
use LogicException;

class AgencySeeder extends Seeder
{
    /**
     * Columns seeded from the data file, other than the user references.
     *
     * @var list<string>
     */
    private const COLUMNS = ['name', 'license_no', 'owner_name', 'contact_person', 'phone', 'email', 'address', 'is_active', 'remarks', 'created_at', 'updated_at', 'deleted_at'];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $administratorId = User::query()
            ->whereHas('role', fn ($query) => $query->whereIn('name', ['administrator', 'super-admin']))
            ->value('id')
            ?? throw new LogicException('Seed an administrator account before seeding agencies.');
        $userIds = User::pluck('id', 'email')->all();

        foreach (array_chunk($this->records(), 200) as $records) {
            Agency::upsert(
                array_map(fn (array $record): array => array_replace(
                    array_fill_keys(self::COLUMNS, null),
                    array_intersect_key($record, array_flip(self::COLUMNS)),
                    [
                        'created_by' => $userIds[$record['created_by_email'] ?? ''] ?? $administratorId,
                        'updated_by' => isset($record['updated_by_email']) ? ($userIds[$record['updated_by_email']] ?? $administratorId) : null,
                    ],
                ), $records),
                ['name'],
                array_values(array_diff([...self::COLUMNS, 'created_by', 'updated_by'], ['name'])),
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws JsonException
     */
    private function records(): array
    {
        return json_decode(
            file_get_contents(database_path('seeders/data/agencies.json')),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
