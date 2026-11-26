<?php

namespace Database\Seeders;

use App\Models\TokenCategory;
use Illuminate\Database\Seeder;

class TokenCategorySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        TokenCategory::upsert(
            array_map(fn (array $record): array => $record + [
                'description' => null,
                'default_fee' => null,
                'is_active' => true,
            ], $this->records()),
            ['code'],
            ['name', 'description', 'default_fee', 'is_active', 'display_order', 'created_at', 'updated_at'],
        );
    }

    /**
     * @return array<int, array{name: string, code: string, display_order: int, created_at: string, updated_at: string}>
     */
    private function records(): array
    {
        return [
            ['name' => 'Demand Letter Submission', 'code' => 'DLS', 'display_order' => 1, 'created_at' => '2026-09-15 16:49:23', 'updated_at' => '2026-09-28 09:20:23'],
            ['name' => 'Worker Replacement', 'code' => 'WR', 'display_order' => 3, 'created_at' => '2026-09-15 16:49:23', 'updated_at' => '2026-10-14 13:28:52'],
            ['name' => 'Visa Attestation', 'code' => 'VA', 'display_order' => 2, 'created_at' => '2026-09-15 16:49:23', 'updated_at' => '2026-10-14 13:28:43'],
            ['name' => 'Changing Job Category/Tittle', 'code' => 'CJC', 'display_order' => 0, 'created_at' => '2026-09-18 13:27:13', 'updated_at' => '2026-09-18 13:27:49'],
            ['name' => 'Request for Confirmation Letter', 'code' => 'RC', 'display_order' => 0, 'created_at' => '2026-10-02 12:20:14', 'updated_at' => '2026-10-02 12:20:14'],
            ['name' => 'Re-Medical Request', 'code' => 'RM', 'display_order' => 4, 'created_at' => '2026-10-02 13:11:01', 'updated_at' => '2026-10-14 13:29:00'],
            ['name' => 'Removal of Workers Name', 'code' => 'RN', 'display_order' => 2, 'created_at' => '2026-10-09 16:07:28', 'updated_at' => '2026-10-09 16:07:28'],
            ['name' => 'Ammend Passport Number', 'code' => 'AP', 'display_order' => 1, 'created_at' => '2026-10-12 12:59:11', 'updated_at' => '2026-10-12 12:59:11'],
            ['name' => 'Ammend Name', 'code' => 'AN', 'display_order' => 2, 'created_at' => '2026-10-13 12:09:12', 'updated_at' => '2026-10-13 12:09:12'],
            ['name' => "Ammend Father's Name", 'code' => 'AFN', 'display_order' => 1, 'created_at' => '2026-10-13 14:31:38', 'updated_at' => '2026-10-13 14:31:38'],
            ['name' => 'Others', 'code' => 'O', 'display_order' => 1, 'created_at' => '2026-10-23 13:59:08', 'updated_at' => '2026-10-23 13:59:08'],
            ['name' => 'Agency Change', 'code' => 'AC', 'display_order' => 1, 'created_at' => '2026-10-30 13:25:49', 'updated_at' => '2026-10-30 13:25:49'],
        ];
    }
}
