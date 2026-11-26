<?php

namespace Database\Seeders;

use App\Models\Desk;
use App\Models\Token;
use App\Models\TokenDeskHistory;
use App\Models\TokenStatusHistory;
use App\Models\TokenTransferHistory;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerChangeHistory;
use App\Models\WorkerStatusHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use JsonException;
use LogicException;

class HistorySeeder extends Seeder
{
    /**
     * Each history table with its model, its own columns, and its references to other records.
     *
     * A reference maps a foreign key column to the lookup that resolves it, the data file key that holds the
     * natural key, and whether a missing value falls back to the administrator account.
     *
     * @var array<string, array{model: class-string<Model>, columns: list<string>, references: array<string, array{lookup: string, key: string, required: bool}>}>
     */
    private const TABLES = [
        'token_status_histories' => [
            'model' => TokenStatusHistory::class,
            'columns' => ['field', 'previous_value', 'new_value', 'note', 'created_at', 'updated_at'],
            'references' => [
                'token_id' => ['lookup' => 'tokens', 'key' => 'token_number', 'required' => true],
                'changed_by' => ['lookup' => 'users', 'key' => 'changed_by_email', 'required' => false],
            ],
        ],
        'token_transfer_histories' => [
            'model' => TokenTransferHistory::class,
            'columns' => ['remarks', 'transferred_at', 'created_at', 'updated_at'],
            'references' => [
                'token_id' => ['lookup' => 'tokens', 'key' => 'token_number', 'required' => true],
                'previous_holder_id' => ['lookup' => 'users', 'key' => 'previous_holder_email', 'required' => false],
                'new_holder_id' => ['lookup' => 'users', 'key' => 'new_holder_email', 'required' => false],
                'transferred_by' => ['lookup' => 'users', 'key' => 'transferred_by_email', 'required' => true],
            ],
        ],
        'token_desk_histories' => [
            'model' => TokenDeskHistory::class,
            'columns' => ['remarks', 'arrived_at', 'departed_at', 'created_at', 'updated_at'],
            'references' => [
                'token_id' => ['lookup' => 'tokens', 'key' => 'token_number', 'required' => true],
                'previous_desk_id' => ['lookup' => 'desks', 'key' => 'previous_desk_code', 'required' => false],
                'new_desk_id' => ['lookup' => 'desks', 'key' => 'new_desk_code', 'required' => true],
                'changed_by' => ['lookup' => 'users', 'key' => 'changed_by_email', 'required' => true],
            ],
        ],
        'worker_change_histories' => [
            'model' => WorkerChangeHistory::class,
            'columns' => ['action', 'field', 'old_value', 'new_value', 'created_at', 'updated_at'],
            'references' => [
                'worker_id' => ['lookup' => 'workers', 'key' => 'passport_number', 'required' => true],
                'user_id' => ['lookup' => 'users', 'key' => 'user_email', 'required' => false],
            ],
        ],
        'worker_status_histories' => [
            'model' => WorkerStatusHistory::class,
            'columns' => ['field', 'previous_value', 'new_value', 'remarks', 'created_at', 'updated_at'],
            'references' => [
                'worker_id' => ['lookup' => 'workers', 'key' => 'passport_number', 'required' => true],
                'changed_by' => ['lookup' => 'users', 'key' => 'changed_by_email', 'required' => true],
            ],
        ],
    ];

    /**
     * Run the database seeds.
     *
     * History rows have no natural key, so a row is only inserted when no identical row already exists.
     */
    public function run(): void
    {
        $administratorId = User::query()
            ->whereHas('role', fn ($query) => $query->whereIn('name', ['administrator', 'super-admin']))
            ->value('id')
            ?? throw new LogicException('Seed an administrator account before seeding histories.');

        $lookups = [
            'tokens' => Token::withTrashed()->pluck('id', 'token_number')->all(),
            'workers' => Worker::withTrashed()->pluck('id', 'passport_number')->all(),
            'users' => User::pluck('id', 'email')->all(),
            'desks' => Desk::pluck('id', 'code')->all(),
        ];

        DB::transaction(function () use ($administratorId, $lookups): void {
            foreach (self::TABLES as $table => $definition) {
                $columns = [...array_keys($definition['references']), ...$definition['columns']];
                $existingRowCounts = [];

                foreach ($definition['model']::query()->toBase()->get($columns) as $existingRow) {
                    $fingerprint = $this->fingerprint((array) $existingRow, $columns);
                    $existingRowCounts[$fingerprint] = ($existingRowCounts[$fingerprint] ?? 0) + 1;
                }

                $newRows = [];

                foreach ($this->records($table) as $record) {
                    $row = array_replace(
                        array_fill_keys($columns, null),
                        array_intersect_key($record, array_flip($definition['columns'])),
                    );

                    foreach ($definition['references'] as $column => $reference) {
                        $row[$column] = $this->resolveReference($table, $record[$reference['key']] ?? null, $reference, $lookups, $administratorId);
                    }

                    $fingerprint = $this->fingerprint($row, $columns);

                    if (($existingRowCounts[$fingerprint] ?? 0) > 0) {
                        $existingRowCounts[$fingerprint]--;

                        continue;
                    }

                    $newRows[] = $row;
                }

                foreach (array_chunk($newRows, 200) as $rows) {
                    $definition['model']::insert($rows);
                }
            }
        });
    }

    /**
     * @param  array{lookup: string, key: string, required: bool}  $reference
     * @param  array<string, array<string, int>>  $lookups
     */
    private function resolveReference(string $table, ?string $naturalKey, array $reference, array $lookups, int $administratorId): ?int
    {
        if ($reference['lookup'] === 'tokens' || $reference['lookup'] === 'workers') {
            return $lookups[$reference['lookup']][$naturalKey ?? '']
                ?? throw new LogicException("History [{$table}] references {$reference['lookup']} [{$naturalKey}] that was not seeded.");
        }

        $id = $naturalKey === null ? null : ($lookups[$reference['lookup']][$naturalKey] ?? null);

        if ($id === null && $reference['required']) {
            if ($reference['lookup'] === 'users') {
                return $administratorId;
            }

            throw new LogicException("History [{$table}] references {$reference['lookup']} [{$naturalKey}] that was not seeded.");
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $columns
     */
    private function fingerprint(array $row, array $columns): string
    {
        return json_encode(array_map(
            fn (string $column): ?string => $row[$column] === null ? null : (string) $row[$column],
            $columns,
        ), JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws JsonException
     */
    private function records(string $table): array
    {
        return json_decode(
            file_get_contents(database_path("seeders/data/{$table}.json")),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
