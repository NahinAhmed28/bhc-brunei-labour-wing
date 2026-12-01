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

    #[TestWith(['administrator'])]
    #[TestWith(['super-admin'])]
    public function test_admin_creates_one_hashed_login_from_saved_email(string $adminRole): void
    {
        $admin = $this->staff($adminRole);
        $agency = $this->agency();

        $this->actingAs($admin)->post(route('agencies.portal.store', $agency), $this->passwordData())
            ->assertRedirect()->assertSessionHas('success', 'Portal login created.');

        $user = $agency->portalUser()->firstOrFail();
        $this->assertSame($agency->email, $user->email);
        $this->assertSame('agency', $user->role->name);
        $this->assertSame($agency->id, $user->agency_id);
        $this->assertNull($user->company_id);
        $this->assertTrue(Hash::check('Portal password 123', $user->password));
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'create', 'record_id' => (string) $user->id, 'user_id' => $admin->id]);

        $this->post(route('agencies.portal.store', $agency), $this->passwordData())
            ->assertSessionHasErrors(['portal_access' => 'This agency already has a portal login.']);
        $this->assertSame(1, $agency->portalUser()->count());
    }

    public function test_creation_requires_saved_email_and_rejects_any_existing_user_email(): void
    {
        $agency = $this->agency(['email' => null]);
        $this->actingAs($this->staff())->post(route('agencies.portal.store', $agency), $this->passwordData())
            ->assertSessionHasErrors(['portal_access' => 'Save an email address on this agency before creating a portal login.']);
        $this->assertFalse($agency->portalUser()->exists());

        User::factory()->create(['email' => 'shared@example.com']);
        $agency->update(['email' => 'SHARED@example.com']);

        $this->post(route('agencies.portal.store', $agency), $this->passwordData())
            ->assertSessionHasErrors(['portal_access' => 'This email address is already used by another user.']);
        $this->assertFalse($agency->portalUser()->exists());
    }

    #[TestWith(['short', 'short', 'The password field must be at least 8 characters.'])]
    #[TestWith(['Portal password 123', 'Different password', 'The password field confirmation does not match.'])]
    public function test_admin_password_requires_minimum_length_and_confirmation(string $password, string $confirmation, string $message): void
    {
        $agency = $this->agency();

        $this->actingAs($this->staff())->post(route('agencies.portal.store', $agency), ['password' => $password, 'password_confirmation' => $confirmation])
            ->assertSessionHasErrors(['password' => $message]);

        $this->assertFalse($agency->portalUser()->exists());
    }

    public function test_admin_resets_password_and_login_email_stays_locked_after_master_edit(): void
    {
        $portalUser = $this->portalUser();
        $agency = $portalUser->agency;
        $admin = $this->staff();

        $this->actingAs($admin)->put(route('agencies.update', $agency), ['name' => $agency->name, 'email' => 'changed@example.com', 'is_active' => true])
            ->assertRedirect();
        $this->assertSame('changed@example.com', $agency->fresh()->email);
        $this->assertSame('portal@example.com', $portalUser->fresh()->email);
        $this->get(route('agencies.edit', $agency))->assertSee('This login still uses portal@example.com.');

        $this->put(route('agencies.portal.password', $agency), $this->passwordData('Reset password 456'))
            ->assertRedirect()->assertSessionHas('success', 'Portal password reset.');
        $this->assertTrue(Hash::check('Reset password 456', $portalUser->fresh()->password));
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'reset-password', 'record_id' => (string) $portalUser->id]);

        $this->put(route('agencies.portal.password', $agency), $this->passwordData() + ['email' => 'hijack@example.com'])
            ->assertSessionHasErrors(['email' => 'The portal login email is locked and cannot be changed.']);
        $this->assertSame('portal@example.com', $portalUser->fresh()->email);
        $this->assertTrue(Hash::check('Reset password 456', $portalUser->fresh()->password));
    }

    public function test_company_edit_page_has_no_portal_access_panel(): void
    {
        $company = $this->company();
        $this->companyUser($company);

        $this->actingAs($this->staff())->get(route('agencies.edit', $this->agency()))
            ->assertOk()->assertSee('id="portal-access-title"', false);
        $this->get(route('companies.edit', $company))
            ->assertOk()
            ->assertDontSee('id="portal-access-title"', false)
            ->assertDontSeeText('Create login');
    }

    public function test_admin_activates_and_deactivates_portal_login_with_audit(): void
    {
        $portalUser = $this->portalUser();
        $route = route('agencies.portal.status', $portalUser->agency);

        $this->actingAs($this->staff())->patch($route, ['is_active' => false])->assertRedirect();
        $this->assertFalse($portalUser->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'deactivate', 'record_id' => (string) $portalUser->id]);

        $this->patch($route, ['is_active' => true])->assertRedirect();
        $this->assertTrue($portalUser->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['module' => 'portal-access', 'action' => 'activate', 'record_id' => (string) $portalUser->id]);
    }

    public function test_portal_login_uses_existing_login_and_ignores_staff_intended_url(): void
    {
        $portalUser = $this->portalUser();

        $this->withSession(['url.intended' => route('tokens.index')])->post(route('login.attempt'), ['email' => $portalUser->email, 'password' => 'Portal password 123'])
            ->assertRedirect(route('portal.dashboard'));

        $this->assertAuthenticatedAs($portalUser);
        $this->assertDatabaseHas('login_attempts', ['email' => $portalUser->email, 'successful' => true]);
    }

    #[TestWith(['user'])]
    #[TestWith(['parent'])]
    #[TestWith(['deleted'])]
    public function test_inactive_or_deleted_account_owner_cannot_log_in(string $inactive): void
    {
        $portalUser = $this->portalUser();
        if ($inactive === 'user') {
            $portalUser->update(['is_active' => false]);
        } elseif ($inactive === 'deleted') {
            $portalUser->agency->delete();
        } else {
            $portalUser->agency->update(['is_active' => false]);
        }

        $this->post(route('login.attempt'), ['email' => $portalUser->email, 'password' => 'Portal password 123'])
            ->assertSessionHasErrors(['email' => 'This account or its agency is inactive.']);

        $this->assertGuest();
        $this->assertDatabaseHas('login_attempts', ['email' => $portalUser->email, 'successful' => false]);
    }

    public function test_company_login_cannot_sign_in_or_use_an_existing_session(): void
    {
        $companyUser = $this->companyUser($this->company());

        $this->post(route('login.attempt'), ['email' => $companyUser->email, 'password' => 'Portal password 123'])
            ->assertSessionHasErrors(['email' => 'Company portal logins are no longer available.']);

        $this->assertGuest();
        $this->assertDatabaseHas('login_attempts', ['email' => $companyUser->email, 'successful' => false]);

        $this->actingAs($companyUser)->get(route('portal.dashboard'))->assertForbidden();
        $this->get(route('dashboard'))->assertForbidden();
    }

    public function test_parent_deactivation_blocks_an_existing_portal_session(): void
    {
        $portalUser = $this->portalUser();
        $this->actingAs($portalUser);
        $portalUser->agency->update(['is_active' => false]);

        $this->get(route('portal.dashboard'))->assertForbidden();
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_portal_user_changes_only_password_and_must_supply_current_password(): void
    {
        $portalUser = $this->portalUser();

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
        $agency = $this->agency();
        $this->actingAs($this->staff($role))->post(route('agencies.portal.store', $agency), $this->passwordData())->assertForbidden();
        $this->put(route('agencies.portal.password', $agency), $this->passwordData())->assertForbidden();
        $this->patch(route('agencies.portal.status', $agency), ['is_active' => true])->assertForbidden();
        $this->assertFalse($agency->portalUser()->exists());
    }

    public function test_generic_user_management_cannot_change_portal_identity_or_create_unlinked_accounts(): void
    {
        $portalUser = $this->portalUser();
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
        $agency = $this->agency();

        $this->actingAs($this->staff())->post(route('agencies.portal.store', $agency), $this->passwordData() + ['email' => 'different@example.com'])
            ->assertSessionHasErrors('email');

        $this->assertFalse($agency->portalUser()->exists());
    }

    private function staff(string $name = 'administrator'): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $name], ['label' => $name])->id]);
    }

    /** @param array<string, mixed> $attributes */
    private function agency(array $attributes = []): Agency
    {
        return Agency::create($attributes + ['name' => 'Portal Business', 'email' => 'portal@example.com', 'is_active' => true]);
    }

    private function company(): Company
    {
        return Company::create(['name' => 'Portal Company', 'email' => 'company@example.com', 'is_active' => true]);
    }

    private function portalUser(): User
    {
        $agency = $this->agency();

        return User::factory()->create([
            'name' => $agency->name,
            'email' => $agency->email,
            'role_id' => Role::where('name', 'agency')->firstOrFail()->id,
            'agency_id' => $agency->id,
            'password' => 'Portal password 123',
            'is_active' => true,
        ]);
    }

    /** A login on the retired company portal role, linked to an active company. */
    private function companyUser(Company $company): User
    {
        return User::factory()->create([
            'name' => $company->name,
            'email' => $company->email,
            'role_id' => Role::where('name', 'company')->firstOrFail()->id,
            'company_id' => $company->id,
            'password' => 'Portal password 123',
            'is_active' => true,
        ]);
    }

    /** @return array{password: string, password_confirmation: string} */
    private function passwordData(string $password = 'Portal password 123'): array
    {
        return ['password' => $password, 'password_confirmation' => $password];
    }
}
