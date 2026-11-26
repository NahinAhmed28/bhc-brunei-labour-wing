<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Document;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PortalMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_upgrade_preserves_existing_data_and_backfills_approved_token_locks(): void
    {
        $migrations = $this->portalMigrations();
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        $records = $this->legacyRecords();
        $userBefore = $records['user']->getAttributes();
        $tokenBefore = $records['token']->getAttributes();
        $documentBefore = $records['document']->getAttributes();
        $agencyRole = Role::create(['name' => 'agency', 'label' => 'Agency']);
        $fallbackTokenId = DB::table('tokens')->insertGetId(array_replace($tokenBefore, [
            'id' => null,
            'token_number' => 'DLS-FALLBACK',
            'created_at' => '2026-09-01 10:30:00',
            'updated_at' => null,
        ]));

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertSame($userBefore, Arr::only($records['user']->fresh()->getAttributes(), array_keys($userBefore)));
        $this->assertSame($tokenBefore, Arr::only($records['token']->fresh()->getAttributes(), array_keys($tokenBefore)));
        $this->assertSame($documentBefore, $records['document']->fresh()->getAttributes());
        $this->assertDatabaseHas('tokens', ['id' => $records['token']->id, 'submitted_via' => 'staff', 'accepted_at' => '2026-09-02 11:30:00']);
        $this->assertDatabaseHas('tokens', ['id' => $fallbackTokenId, 'accepted_at' => '2026-09-01 10:30:00']);
        $this->assertDatabaseHas('roles', ['id' => $agencyRole->id, 'name' => 'agency', 'label' => 'Agency']);
        $this->assertSame(1, Role::where('name', 'agency')->count());
        $this->assertDatabaseHas('roles', ['name' => 'company', 'label' => 'Company']);
        $this->assertTrue($records['token']->fresh()->isPortalLocked());
    }

    public function test_rollback_and_reapply_keep_existing_records_passwords_and_portal_audit_references(): void
    {
        $records = $this->legacyRecords();
        $portalUser = User::factory()->create([
            'email' => 'portal@example.com',
            'role_id' => Role::where('name', 'agency')->firstOrFail()->id,
            'agency_id' => $records['token']->agency_id,
            'is_active' => true,
            'password' => 'Portal password 123',
        ])->fresh();
        $audit = AuditLog::create(['user_id' => $portalUser->id, 'action' => 'create', 'module' => 'portal-access', 'record_type' => User::class, 'record_id' => (string) $portalUser->id]);
        $passwordHash = $portalUser->getRawOriginal('password');
        $staffBefore = $records['user']->only(['id', 'name', 'email', 'role_id', 'password', 'is_active']);
        $documentBefore = $records['document']->getAttributes();
        $migrations = $this->portalMigrations();

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $this->assertSame($staffBefore, $records['user']->fresh()->only(array_keys($staffBefore)));
        $this->assertDatabaseHas('users', ['id' => $portalUser->id, 'email' => 'portal@example.com', 'role_id' => null, 'is_active' => false, 'password' => $passwordHash]);
        $this->assertDatabaseHas('audit_logs', ['id' => $audit->id, 'user_id' => $portalUser->id, 'record_id' => (string) $portalUser->id]);
        $this->assertDatabaseHas('tokens', ['id' => $records['token']->id, 'created_by' => $records['user']->id, 'file_status' => 'approved']);
        $this->assertSame($documentBefore, $records['document']->fresh()->getAttributes());

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseHas('users', ['id' => $portalUser->id, 'agency_id' => null, 'company_id' => null, 'password' => $passwordHash, 'is_active' => false]);
        $this->assertDatabaseHas('audit_logs', ['id' => $audit->id, 'user_id' => $portalUser->id]);
        $this->assertDatabaseHas('tokens', ['id' => $records['token']->id, 'accepted_at' => '2026-09-02 11:30:00']);
        $this->assertSame($documentBefore, $records['document']->fresh()->getAttributes());
    }

    #[TestWith(['agency'])]
    #[TestWith(['company'])]
    public function test_database_refuses_a_second_account_for_the_same_portal_owner(string $kind): void
    {
        $record = $kind === 'agency' ? Agency::create(['name' => 'Agency']) : Company::create(['name' => 'Company']);
        $attributes = ['role_id' => Role::where('name', $kind)->firstOrFail()->id, $kind.'_id' => $record->id];
        User::factory()->create($attributes);

        $this->expectException(UniqueConstraintViolationException::class);

        User::factory()->create($attributes);
    }

    /** @return list<Migration> */
    private function portalMigrations(): array
    {
        return array_map(fn (string $file): Migration => require database_path('migrations/'.$file), [
            '2026_11_26_235926_add_portal_accounts_to_users_table.php',
            '2026_11_27_000058_add_portal_journey_to_tokens.php',
            '2026_11_27_000059_create_token_feedback_table.php',
            '2026_11_27_000100_create_token_activities_table.php',
        ]);
    }

    /** @return array{user: User, token: Token, document: Document} */
    private function legacyRecords(): array
    {
        $user = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'administrator'], ['label' => 'Administrator'])->id,
            'is_active' => true,
        ])->fresh();
        $token = Token::create([
            'token_number' => 'DLS-EXISTING',
            'agency_id' => Agency::create(['name' => 'Existing Agency'])->id,
            'company_id' => Company::create(['name' => 'Existing Company'])->id,
            'token_category_id' => TokenCategory::create(['code' => 'DLS', 'name' => 'Demand Letter Submission'])->id,
            'received_on' => '2026-09-01',
            'demanded_workers' => 4,
            'file_status' => 'approved',
            'created_by' => $user->id,
            'created_at' => '2026-09-01 10:30:00',
            'updated_at' => '2026-09-02 11:30:00',
        ])->fresh();
        $document = Document::create([
            'token_id' => $token->id, 'type' => 'demand-letter',
            'collection_key' => 'a31c87f1-75e8-490c-a49b-5468ebf07c88', 'version' => 3,
            'original_name' => 'existing-demand.pdf', 'path' => 'documents/tokens/existing.pdf',
            'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $user->id,
        ])->fresh();

        return compact('user', 'token', 'document');
    }
}
