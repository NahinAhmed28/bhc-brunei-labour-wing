<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PortalAccountTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['agency', 'administrator'])]
    #[TestWith(['company', 'administrator'])]
    #[TestWith(['agency', 'super-admin'])]
    #[TestWith(['company', 'super-admin'])]
    public function test_admin_creates_one_hashed_login_from_saved_email(string $kind, string $adminRole): void
    {
        $admin = $this->staff($adminRole);
        $record = $this->record($kind);

        $this->actingAs($admin)->post(route($this->routePrefix($kind).'.portal.store', $record), $this->passwordData())
            ->assertRedirect()->assertSessionHas('success', 'Portal login created.');

        $user = $record->portalUser()->firstOrFail();
        $this->assertSame($record->email, $user->email);
        $this->assertSame($kind, $user->role->name);
        $this->assertSame($record->id, $user->{$kind.'_id'});
        $this->assertNull($user->{$kind === 'agency' ? 'company_id' : 'agency_id'});
        $this->assertTrue(Hash::check('Portal password 123', $user->password));
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'create', 'record_id' => (string) $user->id, 'user_id' => $admin->id]);

        $this->post(route($this->routePrefix($kind).'.portal.store', $record), $this->passwordData())
            ->assertSessionHasErrors(['portal_access' => 'This record already has a portal login.']);
        $this->assertSame(1, $record->portalUser()->count());
    }

    #[TestWith(['agency'])]
    #[TestWith(['company'])]
    public function test_creation_requires_saved_email_and_rejects_any_existing_user_email(string $kind): void
    {
        $record = $this->record($kind, ['email' => null]);
        $this->actingAs($this->staff())->post(route($this->routePrefix($kind).'.portal.store', $record), $this->passwordData())
            ->assertSessionHasErrors(['portal_access' => 'Save an email address on this record before creating a portal login.']);
        $this->assertFalse($record->portalUser()->exists());

        User::factory()->create(['email' => 'shared@example.com']);
        $record->update(['email' => 'SHARED@example.com']);

        $this->post(route($this->routePrefix($kind).'.portal.store', $record), $this->passwordData())
            ->assertSessionHasErrors(['portal_access' => 'This email address is already used by another user.']);
        $this->assertFalse($record->portalUser()->exists());
    }

    #[TestWith(['short', 'short', 'The password field must be at least 8 characters.'])]
    #[TestWith(['Portal password 123', 'Different password', 'The password field confirmation does not match.'])]
    public function test_admin_password_requires_minimum_length_and_confirmation(string $password, string $confirmation, string $message): void
    {
        $record = $this->record('agency');

        $this->actingAs($this->staff())->post(route('agencies.portal.store', $record), ['password' => $password, 'password_confirmation' => $confirmation])
            ->assertSessionHasErrors(['password' => $message]);

        $this->assertFalse($record->portalUser()->exists());
    }

    #[TestWith(['agency'])]
    #[TestWith(['company'])]
    public function test_admin_resets_password_and_login_email_stays_locked_after_master_edit(string $kind): void
    {
        $portalUser = $this->portalUser($kind);
        $record = $portalUser->{$kind};
        $routePrefix = $this->routePrefix($kind);
        $admin = $this->staff();

        $this->actingAs($admin)->put(route($routePrefix.'.update', $record), ['name' => $record->name, 'email' => 'changed@example.com', 'is_active' => true])
            ->assertRedirect();
        $this->assertSame('changed@example.com', $record->fresh()->email);
        $this->assertSame('portal@example.com', $portalUser->fresh()->email);
        $this->get(route($routePrefix.'.edit', $record))->assertSee('This login still uses portal@example.com.');

        $this->put(route($routePrefix.'.portal.password', $record), $this->passwordData('Reset password 456'))
            ->assertRedirect()->assertSessionHas('success', 'Portal password reset.');
        $this->assertTrue(Hash::check('Reset password 456', $portalUser->fresh()->password));
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'reset-password', 'record_id' => (string) $portalUser->id]);

        $this->put(route($routePrefix.'.portal.password', $record), $this->passwordData() + ['email' => 'hijack@example.com'])
            ->assertSessionHasErrors(['email' => 'The portal login email is locked and cannot be changed.']);
        $this->assertSame('portal@example.com', $portalUser->fresh()->email);
        $this->assertTrue(Hash::check('Reset password 456', $portalUser->fresh()->password));
    }

    #[TestWith(['agency'])]
    #[TestWith(['company'])]
    public function test_admin_activates_and_deactivates_portal_login_with_audit(string $kind): void
    {
        $portalUser = $this->portalUser($kind);
        $record = $portalUser->{$kind};
        $route = route($this->routePrefix($kind).'.portal.status', $record);

        $this->actingAs($this->staff())->patch($route, ['is_active' => false])->assertRedirect();
        $this->assertFalse($portalUser->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'deactivate', 'record_id' => (string) $portalUser->id]);

        $this->patch($route, ['is_active' => true])->assertRedirect();
        $this->assertTrue($portalUser->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'activate', 'record_id' => (string) $portalUser->id]);
    }

    #[TestWith(['agency'])]
    #[TestWith(['company'])]
    public function test_portal_login_uses_existing_login_and_ignores_staff_intended_url(string $kind): void
    {
        $portalUser = $this->portalUser($kind);

        $this->withSession(['url.intended' => route('tokens.index')])->post(route('login.attempt'), ['email' => $portalUser->email, 'password' => 'Portal password 123'])
            ->assertRedirect(route('portal.dashboard'));

        $this->assertAuthenticatedAs($portalUser);
        $this->assertDatabaseHas('login_attempts', ['email' => $portalUser->email, 'successful' => true]);
    }

    #[TestWith(['agency', 'user'])]
    #[TestWith(['company', 'user'])]
    #[TestWith(['agency', 'parent'])]
    #[TestWith(['company', 'parent'])]
    #[TestWith(['agency', 'deleted'])]
    #[TestWith(['company', 'deleted'])]
    public function test_inactive_or_deleted_account_owner_cannot_log_in(string $kind, string $inactive): void
    {
        $portalUser = $this->portalUser($kind);
        if ($inactive === 'user') {
            $portalUser->update(['is_active' => false]);
        } elseif ($inactive === 'deleted') {
            $portalUser->{$kind}->delete();
        } else {
            $portalUser->{$kind}->update(['is_active' => false]);
        }

        $this->post(route('login.attempt'), ['email' => $portalUser->email, 'password' => 'Portal password 123'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseHas('login_attempts', ['email' => $portalUser->email, 'successful' => false]);
    }

    #[TestWith(['agency'])]
    #[TestWith(['company'])]
    public function test_parent_deactivation_blocks_an_existing_portal_session(string $kind): void
    {
        $portalUser = $this->portalUser($kind);
        $this->actingAs($portalUser);
        $portalUser->{$kind}->update(['is_active' => false]);

        $this->get(route('portal.dashboard'))->assertForbidden();
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_portal_user_changes_only_password_and_must_supply_current_password(): void
    {
        $portalUser = $this->portalUser('agency');

        $this->actingAs($portalUser)->put(route('portal.password.update'), $this->passwordData('New password 456') + ['current_password' => 'incorrect'])
            ->assertRedirect()->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('Portal password 123', $portalUser->fresh()->password));

        $this->put(route('portal.password.update'), $this->passwordData('New password 456') + ['current_password' => 'Portal password 123', 'email' => 'changed@example.com', 'name' => 'Changed name'])
            ->assertSessionHasErrors(['email', 'name']);
        $this->assertSame('portal@example.com', $portalUser->fresh()->email);

        $this->put(route('portal.password.update'), $this->passwordData('New password 456') + ['current_password' => 'Portal password 123'])
            ->assertRedirect(route('portal.password.edit'))->assertSessionHas('success', 'Password changed.');
        $this->assertTrue(Hash::check('New password 456', $portalUser->fresh()->password));
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'change-password', 'user_id' => $portalUser->id]);
    }

    public function test_staff_cannot_use_portal_password_change(): void
    {
        $this->actingAs($this->staff())->get(route('portal.password.edit'))->assertForbidden();
        $this->put(route('portal.password.update'), $this->passwordData() + ['current_password' => 'password'])->assertForbidden();
    }

    #[TestWith(['data-entry'])]
    #[TestWith(['viewer'])]
    public function test_non_admin_staff_cannot_manage_portal_access(string $role): void
    {
        $record = $this->record('agency');
        $this->actingAs($this->staff($role))->post(route('agencies.portal.store', $record), $this->passwordData())->assertForbidden();
        $this->put(route('agencies.portal.password', $record), $this->passwordData())->assertForbidden();
        $this->patch(route('agencies.portal.status', $record), ['is_active' => true])->assertForbidden();
        $this->assertFalse($record->portalUser()->exists());
    }

    public function test_generic_user_management_cannot_change_portal_identity_or_create_unlinked_accounts(): void
    {
        $portalUser = $this->portalUser('agency');
        $superAdmin = $this->staff('super-admin');

        $this->actingAs($superAdmin)->put(route('users.update', $portalUser), ['name' => 'Changed name', 'email' => 'changed@example.com', 'role_id' => $superAdmin->role_id])
            ->assertForbidden();
        $this->assertSame('portal@example.com', $portalUser->fresh()->email);
        $this->get(route('users.edit', $portalUser))->assertRedirect(route('agencies.edit', $portalUser->agency_id));

        $this->post(route('users.store'), ['name' => 'Unlinked portal', 'email' => 'unlinked@example.com', 'role_id' => $portalUser->role_id] + $this->passwordData())
            ->assertSessionHasErrors('role_id');
        $this->assertDatabaseMissing('users', ['email' => 'unlinked@example.com']);

        $this->put(route('users.update', $superAdmin), ['name' => $superAdmin->name, 'email' => $superAdmin->email, 'role_id' => $portalUser->role_id, 'is_active' => true])
            ->assertSessionHasErrors('role_id');
        $this->assertTrue($superAdmin->fresh()->isSuperAdmin());
    }

    public function test_portal_creation_rejects_request_email_instead_of_changing_saved_login(): void
    {
        $record = $this->record('agency');

        $this->actingAs($this->staff())->post(route('agencies.portal.store', $record), $this->passwordData() + ['email' => 'different@example.com'])
            ->assertSessionHasErrors('email');

        $this->assertFalse($record->portalUser()->exists());
    }

    private function staff(string $name = 'administrator'): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $name], ['label' => $name])->id]);
    }

    /** @param array<string, mixed> $attributes */
    private function record(string $kind, array $attributes = []): Agency|Company
    {
        $model = $kind === 'agency' ? Agency::class : Company::class;

        return $model::create($attributes + ['name' => 'Portal Business', 'email' => 'portal@example.com', 'is_active' => true]);
    }

    private function portalUser(string $kind): User
    {
        $record = $this->record($kind);

        return User::factory()->create([
            'name' => $record->name,
            'email' => $record->email,
            'role_id' => Role::where('name', $kind)->firstOrFail()->id,
            $kind.'_id' => $record->id,
            'password' => 'Portal password 123',
            'is_active' => true,
        ]);
    }

    private function routePrefix(string $kind): string
    {
        return $kind === 'agency' ? 'agencies' : 'companies';
    }

    /** @return array{password: string, password_confirmation: string} */
    private function passwordData(string $password = 'Portal password 123'): array
    {
        return ['password' => $password, 'password_confirmation' => $password];
    }
}
