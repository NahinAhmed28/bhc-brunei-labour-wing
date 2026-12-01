<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PortalUserControllerTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['super-admin'])]
    #[TestWith(['administrator'])]
    public function test_administrators_get_the_menu_item_and_a_list_of_only_agency_logins(string $role): void
    {
        $admin = $this->staff($role);
        $agencyLogin = $this->portalUser('agency', $this->agency(), ['email' => 'agency-login@example.com']);
        $companyLogin = $this->portalUser('company', $this->company(), ['email' => 'company-login@example.com']);

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertSee('href="'.route('portal-users.index').'"', false)
            ->assertSeeText('Agency Users');
        $this->get(route('portal-users.index'))
            ->assertSeeText($agencyLogin->email)
            ->assertDontSeeText($companyLogin->email)
            ->assertSeeText('Dhaka Agency')
            ->assertDontSeeText($admin->email);
    }

    #[TestWith(['data-entry'])]
    #[TestWith(['viewer'])]
    public function test_other_staff_roles_cannot_see_or_manage_portal_logins(string $role): void
    {
        $login = $this->portalUser('agency', $this->agency());
        $this->actingAs($this->staff($role));

        $this->get(route('dashboard'))->assertDontSee('href="'.route('portal-users.index').'"', false);
        $this->get(route('portal-users.index'))->assertForbidden();
        $this->post(route('portal-users.store'), $this->loginData($this->agency('Second Agency')))->assertForbidden();
        $this->delete(route('portal-users.destroy', $login))->assertForbidden();
        $this->assertNotSoftDeleted($login);
    }

    public function test_portal_users_cannot_reach_portal_login_management(): void
    {
        $login = $this->portalUser('agency', $this->agency());

        $this->actingAs($login)->get(route('portal-users.index'))->assertForbidden();
    }

    public function test_creating_a_login_links_the_chosen_agency_with_a_hashed_password(): void
    {
        $agency = $this->agency();
        $admin = $this->staff('administrator');

        $response = $this->actingAs($admin)->post(route('portal-users.store'), ['email' => 'New.Login@Example.com'] + $this->loginData($agency));

        $login = User::where('email', 'new.login@example.com')->sole();
        $response->assertRedirect(route('portal-users.show', $login))->assertSessionHas('success', 'Portal login created.');
        $this->assertTrue($login->isAgency());
        $this->assertSame($agency->id, $login->agency_id);
        $this->assertNull($login->company_id);
        $this->assertTrue(Hash::check('Portal password 123', $login->password));
        $audit = AuditLog::where('module', 'portal-access')->where('action', 'create')->sole();
        $this->assertSame($admin->id, $audit->user_id);
        $this->assertSame($agency->id, $audit->new_values['agency_id']);
        $this->assertArrayNotHasKey('password', $audit->new_values);
    }

    public function test_a_login_cannot_be_linked_to_a_company(): void
    {
        $company = $this->company();
        $agency = $this->agency();

        $this->actingAs($this->staff('super-admin'))->post(route('portal-users.store'), ['company_id' => $company->id] + $this->loginData($agency))
            ->assertSessionHasErrors(['company_id' => 'Portal logins can only be linked to an agency.']);

        $this->assertFalse(User::where('company_id', $company->id)->exists());
        $this->assertFalse($agency->portalUser()->exists());
    }

    public function test_each_agency_has_one_login_and_emails_are_unique_regardless_of_case(): void
    {
        $agency = $this->agency();
        $this->portalUser('agency', $agency, ['email' => 'taken@example.com']);
        $this->actingAs($this->staff('administrator'));

        $this->post(route('portal-users.store'), $this->loginData($agency))
            ->assertSessionHasErrors(['agency_id' => 'This agency already has a portal login.']);
        $this->post(route('portal-users.store'), ['email' => 'TAKEN@example.com'] + $this->loginData($this->agency('Second Agency')))
            ->assertSessionHasErrors(['email' => 'This email address is already used by another user.']);

        $this->assertSame(1, User::whereNotNull('agency_id')->count());
    }

    public function test_editing_changes_the_login_details_but_never_its_linked_record(): void
    {
        $agency = $this->agency();
        $login = $this->portalUser('agency', $agency);
        $rememberToken = $login->remember_token;
        $this->actingAs($this->staff('administrator'));

        $this->put(route('portal-users.update', $login), ['name' => 'Renamed', 'email' => 'renamed@example.com', 'agency_id' => $this->agency('Other Agency')->id])
            ->assertSessionHasErrors(['agency_id' => 'The linked agency cannot change. Delete this login and create a new one instead.']);
        $this->put(route('portal-users.update', $login), [
            'name' => 'Renamed', 'email' => 'renamed@example.com', 'is_active' => '0',
            'password' => 'Changed password 456', 'password_confirmation' => 'Changed password 456',
        ])->assertRedirect(route('portal-users.show', $login));

        $login->refresh();
        $this->assertSame(['Renamed', 'renamed@example.com', false, $agency->id], [$login->name, $login->email, $login->is_active, $login->agency_id]);
        $this->assertTrue(Hash::check('Changed password 456', $login->password));
        $this->assertNotSame($rememberToken, $login->remember_token);
        $this->assertTrue(AuditLog::where('module', 'portal-access')->where('action', 'update')->sole()->new_values['password_changed']);
    }

    public function test_deleting_a_login_keeps_its_history_and_frees_its_email_and_agency_for_a_new_login(): void
    {
        $agency = $this->agency();
        $login = $this->portalUser('agency', $agency, ['name' => 'Agency Operator', 'email' => 'operator@example.com']);
        $token = Token::create([
            'token_number' => 'DLS-12345678', 'token_category_id' => TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS'])->id,
            'company_id' => Company::create(['name' => 'Harbour Company'])->id, 'agency_id' => $agency->id,
            'received_on' => today(), 'demanded_workers' => 3, 'created_by' => $login->id, 'submitted_via' => 'portal',
        ]);
        $admin = $this->staff('super-admin');

        $this->actingAs($admin)->delete(route('portal-users.destroy', $login))
            ->assertRedirect(route('portal-users.index'))
            ->assertSessionHas('success', 'Portal login deleted. Its tokens and history are kept.');

        $this->assertSoftDeleted($login);
        $deleted = User::withTrashed()->find($login->id);
        $this->assertNull($deleted->agency_id);
        $this->assertFalse($deleted->is_active);
        $this->assertSame('operator@example.com', AuditLog::where('action', 'delete')->where('module', 'portal-access')->sole()->old_values['email']);
        $this->get(route('tokens.show', $token))->assertSeeText('Agency Operator');
        $this->post(route('portal-users.store'), ['email' => 'operator@example.com'] + $this->loginData($agency))->assertSessionHasNoErrors();
        $this->post(route('logout'));
        $this->post(route('login.attempt'), ['email' => $deleted->email, 'password' => 'Portal password 123'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_pages_offer_only_unlinked_records_and_show_the_linked_record(): void
    {
        $linkedAgency = $this->agency();
        $freeAgency = $this->agency('Free Agency');
        $login = $this->portalUser('agency', $linkedAgency, ['email' => 'operator@example.com']);
        $this->actingAs($this->staff('administrator'));

        $this->get(route('portal-users.create'))
            ->assertSee('<option value="'.$freeAgency->id.'"', false)
            ->assertDontSee('<option value="'.$linkedAgency->id.'"', false)
            ->assertDontSee('name="company_id"', false);
        $this->get(route('portal-users.show', $login))
            ->assertSeeText('operator@example.com')
            ->assertSeeText('Dhaka Agency')
            ->assertSee('action="'.route('portal-users.destroy', $login).'"', false);
        $this->get(route('portal-users.edit', $login))
            ->assertSeeText('Dhaka Agency')
            ->assertDontSee('name="agency_id"', false);
    }

    public function test_the_list_asks_for_confirmation_before_deleting(): void
    {
        $login = $this->portalUser('agency', $this->agency(), ['email' => 'operator@example.com']);

        $this->actingAs($this->staff('administrator'))->get(route('portal-users.index'))
            ->assertSee('action="'.route('portal-users.destroy', $login).'" data-confirm="Delete the portal login operator@example.com?', false);
    }

    public function test_staff_accounts_are_not_reachable_through_portal_login_management(): void
    {
        $staff = $this->staff('data-entry');
        $this->actingAs($this->staff('super-admin'));

        $this->get(route('portal-users.show', $staff))->assertNotFound();
        $this->get(route('portal-users.edit', $staff))->assertNotFound();
        $this->delete(route('portal-users.destroy', $staff))->assertNotFound();
        $this->assertNotSoftDeleted($staff);
    }

    public function test_a_retired_company_login_can_be_viewed_and_deleted_but_not_edited(): void
    {
        $companyLogin = $this->portalUser('company', $this->company(), ['email' => 'harbour@example.com']);
        $this->actingAs($this->staff('super-admin'));

        $this->get(route('users.edit', $companyLogin))->assertRedirect(route('portal-users.show', $companyLogin));
        $this->get(route('portal-users.show', $companyLogin))->assertOk()
            ->assertSeeText('Retired company portal login')
            ->assertDontSee('href="'.route('portal-users.edit', $companyLogin).'"', false);
        $this->get(route('portal-users.edit', $companyLogin))->assertNotFound();
        $this->put(route('portal-users.update', $companyLogin), ['name' => 'Changed', 'email' => 'harbour@example.com'])->assertNotFound();

        $this->delete(route('portal-users.destroy', $companyLogin))->assertRedirect(route('portal-users.index'));
        $this->assertSoftDeleted($companyLogin);
        $this->assertNull($companyLogin->fresh()->company_id);
        $this->assertFalse(User::withTrashed()->where('email', 'harbour@example.com')->exists());
    }

    private function agency(string $name = 'Dhaka Agency'): Agency
    {
        return Agency::create(['name' => $name, 'email' => str($name)->slug().'@example.com', 'is_active' => true]);
    }

    private function company(): Company
    {
        return Company::create(['name' => 'Harbour Company', 'is_active' => true]);
    }

    /** @param array<string, mixed> $attributes */
    private function portalUser(string $role, Agency|Company $record, array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'role_id' => Role::where('name', $role)->sole()->id, $role.'_id' => $record->id,
            'password' => 'Portal password 123', 'is_active' => true,
        ]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true]);
    }

    /** @return array<string, mixed> */
    private function loginData(Agency $agency): array
    {
        return [
            'agency_id' => $agency->id, 'name' => $agency->name, 'email' => 'login-'.$agency->id.'@example.com',
            'password' => 'Portal password 123', 'password_confirmation' => 'Portal password 123', 'is_active' => '1',
        ];
    }
}
