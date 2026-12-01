<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PortalAccountProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_saved_email_account_can_log_in_with_default_password_and_rerun_retains_it(): void
    {
        $agency = $this->agency(['email' => 'Saved.Email@Example.com']);

        $this->artisan('portal:provision-accounts')->expectsOutput('Created: 1; reset: 0; existing: 0; pending: 0.')->assertSuccessful();

        $user = $agency->portalUser()->firstOrFail();
        $hash = $user->getRawOriginal('password');
        $this->assertSame('Saved.Email@Example.com', $user->email);
        $this->assertSame('agency', $user->role->name);
        $this->assertSame($agency->id, $user->agency_id);
        $this->assertNull($user->company_id);
        $this->assertTrue(Hash::check('password', $hash));
        $this->assertDatabaseHas('audit_logs', ['action' => 'create', 'module' => 'portal-access', 'record_id' => (string) $user->id, 'user_id' => null]);
        $this->assertArrayNotHasKey('password', AuditLog::sole()->new_values);

        $this->artisan('portal:provision-accounts')->expectsOutput('Created: 0; reset: 0; existing: 1; pending: 0.')->assertSuccessful();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertSame($hash, $user->fresh()->getRawOriginal('password'));

        $this->post(route('login.attempt'), ['email' => 'Saved.Email@Example.com', 'password' => 'password'])->assertRedirect(route('portal.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_agency_email_also_saved_on_a_company_is_provisioned_without_a_company_login(): void
    {
        $agency = $this->agency(['name' => 'Absyar Employment Agency', 'email' => 'shared@example.com']);
        $company = Company::create(['name' => 'Harbour Farm', 'email' => 'SHARED@example.com', 'is_active' => true]);

        $this->artisan('portal:provision-accounts')->expectsOutput('Created: 1; reset: 0; existing: 0; pending: 0.')->assertSuccessful();

        $user = User::sole();
        $this->assertSame('agency', $user->role->name);
        $this->assertSame($agency->id, $user->agency_id);
        $this->assertNull($user->company_id);
        $this->assertTrue(Hash::check('password', $user->password));
        $this->assertFalse(User::where('company_id', $company->id)->exists());
    }

    public function test_an_email_shared_by_multiple_agencies_remains_pending(): void
    {
        Storage::fake('local');
        $this->agency(['name' => 'Shared Agency', 'email' => 'shared@example.com']);
        $this->agency(['name' => 'Shared Agency Two', 'email' => 'SHARED@example.com']);

        $this->artisan('portal:provision-accounts', ['--report' => 'reports/shared.csv'])
            ->expectsOutput('Created: 0; reset: 0; existing: 0; pending: 2.')->assertSuccessful();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $rows = $this->report('reports/shared.csv');
        $this->assertSame(['pending', 'pending'], array_column($rows, 'status'));
        $this->assertSame(['The saved email is shared by multiple agencies.'], array_values(array_unique(array_column($rows, 'reason'))));
    }

    public function test_missing_invalid_and_deleted_master_records_are_not_provisioned(): void
    {
        Storage::fake('local');
        $missing = $this->agency(['email' => null]);
        $invalid = $this->agency(['name' => 'Invalid Agency', 'email' => 'not-an-email']);
        $deleted = $this->agency(['name' => 'Deleted Agency', 'email' => 'deleted@example.com']);
        $deleted->delete();

        $this->artisan('portal:provision-accounts', ['--report' => 'reports/invalid.csv'])
            ->expectsOutput('Created: 0; reset: 0; existing: 0; pending: 2.')->assertSuccessful();

        $this->assertFalse($missing->portalUser()->exists());
        $this->assertFalse($invalid->portalUser()->exists());
        $this->assertFalse($deleted->portalUser()->exists());
        $this->assertDatabaseCount('audit_logs', 0);
        $rows = $this->report('reports/invalid.csv');
        $this->assertSame(['No email is saved on this record.', 'The saved email is invalid.'], array_column($rows, 'reason'));
        $this->assertCount(2, $rows);
    }

    public function test_staff_email_collisions_are_normalized_and_staff_identity_and_password_are_preserved(): void
    {
        $staff = User::factory()->create(['email' => ' Staff@Example.com ', 'role_id' => Role::create(['name' => 'viewer', 'label' => 'Viewer'])->id])->fresh();
        $before = $staff->getAttributes();
        $agency = $this->agency(['email' => 'staff@example.com']);

        $this->artisan('portal:provision-accounts', ['--reset-passwords' => true])
            ->expectsOutput('Created: 0; reset: 0; existing: 0; pending: 1.')->assertSuccessful();

        $this->assertSame($before, $staff->fresh()->getAttributes());
        $this->assertFalse($agency->portalUser()->exists());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_reset_flag_changes_only_existing_password_and_remember_token_preserving_inactive_login(): void
    {
        $user = $this->linkedUser($this->agency(), ['name' => 'Existing Login Name', 'is_active' => false]);
        $oldHash = $user->getRawOriginal('password');
        $oldRememberToken = $user->remember_token;
        $identity = $user->only(['name', 'email', 'role_id', 'company_id', 'agency_id', 'is_active']);

        $this->artisan('portal:provision-accounts')->expectsOutput('Created: 0; reset: 0; existing: 1; pending: 0.')->assertSuccessful();
        $this->assertSame($oldHash, $user->fresh()->getRawOriginal('password'));
        $this->assertDatabaseCount('audit_logs', 0);

        $this->artisan('portal:provision-accounts', ['--reset-passwords' => true])->expectsOutput('Created: 0; reset: 1; existing: 0; pending: 0.')->assertSuccessful();

        $this->assertSame($identity, $user->fresh()->only(array_keys($identity)));
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->assertNotSame($oldRememberToken, $user->fresh()->remember_token);
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'reset-password', 'record_id' => (string) $user->id]);
        $this->assertNull(AuditLog::sole()->new_values);
    }

    #[TestWith(['email'])]
    #[TestWith(['role'])]
    #[TestWith(['both-links'])]
    public function test_mismatched_locked_email_or_corrupt_account_links_are_pending_and_unchanged(string $problem): void
    {
        Storage::fake('local');
        $agency = $this->agency();
        $user = $this->linkedUser($agency);
        if ($problem === 'email') {
            $agency->update(['email' => 'new-email@example.com']);
        } elseif ($problem === 'role') {
            $user->update(['role_id' => Role::where('name', 'company')->firstOrFail()->id]);
        } else {
            $user->update(['company_id' => Company::create(['name' => 'Linked Company', 'is_active' => true])->id]);
        }
        $before = $user->fresh()->getAttributes();

        $this->artisan('portal:provision-accounts', ['--reset-passwords' => true, '--report' => 'reports/mismatch.csv'])->assertSuccessful();

        $this->assertSame($before, $user->fresh()->getAttributes());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_logs', 0);
        $row = $this->report('reports/mismatch.csv')[0];
        $this->assertSame('pending', $row['status']);
        $this->assertSame('portal@example.com', $row['login_email']);
        $this->assertSame($problem === 'email' ? 'The saved email differs from the locked login email.' : 'The linked account has an invalid portal role or owner link.', $row['reason']);
    }

    public function test_inactive_parent_stays_inactive_and_cannot_log_in_after_provisioning(): void
    {
        $agency = $this->agency(['is_active' => false]);

        $this->artisan('portal:provision-accounts')->assertSuccessful();

        $user = $agency->portalUser()->firstOrFail();
        $this->assertTrue($user->is_active);
        $this->assertFalse($agency->fresh()->is_active);
        $this->post(route('login.attempt'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_dry_run_reports_new_and_reset_plans_without_changing_accounts_or_audit(): void
    {
        Storage::fake('local');
        $new = $this->agency(['email' => 'new@example.com']);
        $existing = $this->linkedUser($this->agency(['name' => 'Existing Agency']));
        $before = $existing->getAttributes();

        $this->artisan('portal:provision-accounts', ['--dry-run' => true, '--reset-passwords' => true, '--report' => 'reports/dry-run.csv'])
            ->expectsOutput('Dry run - would create: 1; reset: 1; existing: 0; pending: 0.')->assertSuccessful();

        $this->assertFalse($new->portalUser()->exists());
        $this->assertSame($before, $existing->fresh()->getAttributes());
        $this->assertDatabaseCount('audit_logs', 0);
        $rows = $this->report('reports/dry-run.csv');
        $this->assertSame(['would-create', 'would-reset'], array_column($rows, 'status'));
        $this->assertSame(['id', 'name', 'type', 'saved_email', 'login_email', 'status', 'reason'], array_keys($rows[0]));
        $this->assertStringNotContainsString($existing->getRawOriginal('password'), Storage::disk('local')->get('reports/dry-run.csv'));
    }

    public function test_report_path_must_stay_within_local_disk_before_any_account_write(): void
    {
        $agency = $this->agency();

        $this->artisan('portal:provision-accounts', ['--report' => '../outside.csv'])->assertExitCode(2);

        $this->assertFalse($agency->portalUser()->exists());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    /** @param array<string, mixed> $attributes */
    private function agency(array $attributes = []): Agency
    {
        return Agency::create($attributes + ['name' => 'Portal agency', 'email' => 'portal@example.com', 'is_active' => true]);
    }

    /** @param array<string, mixed> $attributes */
    private function linkedUser(Agency $agency, array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'name' => $agency->name, 'email' => $agency->email, 'role_id' => Role::where('name', 'agency')->firstOrFail()->id,
            'agency_id' => $agency->id, 'password' => 'Existing password 123', 'is_active' => true,
        ])->fresh();
    }

    /** @return list<array<string, string>> */
    private function report(string $path): array
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, Storage::disk('local')->get($path));
        rewind($stream);
        $headers = fgetcsv($stream, escape: '');
        $rows = [];
        while (($values = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = array_combine($headers, $values);
        }
        fclose($stream);

        return $rows;
    }
}
