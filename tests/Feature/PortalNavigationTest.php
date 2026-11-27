<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Document;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\TokenFeedback;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PortalNavigationTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['agency'])]
    #[TestWith(['company'])]
    public function test_portal_navigation_links_only_to_portal_actions(string $kind): void
    {
        [$user] = $this->portalAccount($kind);

        $response = $this->actingAs($user)->get(route('portal.dashboard'));

        $response->assertOk()
            ->assertSee('href="'.route('portal.dashboard').'"', false)
            ->assertSee('href="'.route('portal.tokens.index').'"', false)
            ->assertSee('href="'.route('portal.tokens.create').'"', false)
            ->assertSee('href="'.route('portal.password.edit').'"', false)
            ->assertSeeText('Action needed')
            ->assertDontSee('href="'.route('dashboard').'"', false)
            ->assertDontSee('href="'.route('tokens.index').'"', false)
            ->assertDontSee('href="'.route('workers.index').'"', false)
            ->assertDontSee('href="'.route('reports.index').'"', false)
            ->assertDontSee('href="'.route('agencies.index').'"', false)
            ->assertDontSee('href="'.route('companies.index').'"', false)
            ->assertDontSee('href="'.route('audit.index').'"', false)
            ->assertDontSee('href="'.route('users.index').'"', false)
            ->assertDontSee('href="'.route('configuration').'"', false)
            ->assertDontSee('id="management-sector"', false);
    }

    #[TestWith(['agency', 'company_id', 'agency_id'])]
    #[TestWith(['company', 'agency_id', 'company_id'])]
    public function test_new_token_form_offers_only_counterpart_and_demand_inputs(string $kind, string $chosenField, string $fixedField): void
    {
        [$user, $company, $agency] = $this->portalAccount($kind);
        TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);

        $response = $this->actingAs($user)->get(route('portal.tokens.create'));

        $response->assertOk()
            ->assertSeeText($kind === 'agency' ? $agency->name : $company->name)
            ->assertSee('name="'.$chosenField.'"', false)
            ->assertDontSee('name="'.$fixedField.'"', false)
            ->assertSee('name="token_category_id"', false)
            ->assertSee('name="demanded_workers"', false)
            ->assertSee('name="required_visa_attestation"', false)
            ->assertSee('name="required_worker_changes"', false)
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('name="demand_letter"', false)
            ->assertSee('accept=".pdf,application/pdf"', false)
            ->assertDontSee('name="current_holder_id"', false)
            ->assertDontSee('name="current_desk_id"', false)
            ->assertDontSee('name="file_status"', false)
            ->assertDontSee('name="boesl_status"', false)
            ->assertDontSee('name="remarks"', false)
            ->assertDontSee('name="bhc_number"', false)
            ->assertDontSee('name="token_number"', false);
    }

    public function test_edit_form_keeps_company_and_agency_fixed(): void
    {
        [$user, $company, $agency] = $this->portalAccount();
        $token = $this->token($user, $company, $agency);
        TokenFeedback::create(['token_id' => $token->id, 'round' => 1, 'message' => 'Please update the demand.', 'created_by' => User::factory()->create()->id]);

        $this->actingAs($user)->get(route('portal.tokens.edit', $token))
            ->assertOk()
            ->assertSeeText($agency->name)
            ->assertSeeText($company->name)
            ->assertDontSee('name="company_id"', false)
            ->assertDontSee('name="agency_id"', false)
            ->assertDontSee('name="demand_letter"', false)
            ->assertSee('action="'.route('portal.tokens.update', $token).'"', false);
    }

    public function test_password_page_has_no_profile_fields(): void
    {
        [$user] = $this->portalAccount();

        $this->actingAs($user)->get(route('portal.password.edit'))
            ->assertOk()
            ->assertSee('name="current_password"', false)
            ->assertSee('name="password"', false)
            ->assertSee('name="password_confirmation"', false)
            ->assertDontSee('name="email"', false)
            ->assertDontSee('name="name"', false)
            ->assertDontSee('name="role_id"', false);
    }

    public function test_token_page_shows_version_downloads_feedback_and_read_only_state_after_acceptance(): void
    {
        [$user, $company, $agency] = $this->portalAccount();
        $token = $this->token($user, $company, $agency);
        $staff = User::factory()->create(['name' => 'Reviewing Officer']);
        TokenFeedback::create(['token_id' => $token->id, 'round' => 1, 'message' => 'Please upload a clear letter.', 'created_by' => $staff->id]);
        $documents = collect([1, 2])->map(fn (int $version): Document => Document::create([
            'token_id' => $token->id, 'type' => 'demand-letter', 'collection_key' => 'demand-collection',
            'version' => $version, 'original_name' => 'demand-v'.$version.'.pdf', 'path' => 'letters/v'.$version.'.pdf',
            'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $user->id,
        ]));

        $response = $this->actingAs($user)->get(route('portal.tokens.show', $token));

        $response->assertOk()
            ->assertSeeText('Feedback round 1')
            ->assertSeeText('Please upload a clear letter.')
            ->assertSeeText('Reviewing Officer')
            ->assertSee('action="'.route('portal.tokens.resubmit', $token).'"', false)
            ->assertSee('action="'.route('portal.tokens.documents.store', $token).'"', false)
            ->assertDontSeeText('Private staff remarks');
        foreach ($documents as $document) {
            $response->assertSee('href="'.route('portal.tokens.documents.download', [$token, $document]).'"', false);
        }

        $token->update(['file_status' => 'approved', 'accepted_at' => now()]);

        $locked = $this->get(route('portal.tokens.show', $token));

        $locked->assertOk()
            ->assertSeeText('This token is locked for updates.')
            ->assertSeeText('Accepted by BHC')
            ->assertDontSee('href="'.route('portal.tokens.edit', $token).'"', false)
            ->assertDontSee('action="'.route('portal.tokens.resubmit', $token).'"', false)
            ->assertDontSee('enctype="multipart/form-data"', false);
        foreach ($documents as $document) {
            $locked->assertSee('href="'.route('portal.tokens.documents.download', [$token, $document]).'"', false);
        }
    }

    public function test_staff_navigation_and_portal_route_permissions_remain_separate(): void
    {
        $role = Role::create(['name' => 'super-admin', 'label' => 'Super Administrator']);
        $staff = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertSee('href="'.route('workers.index').'"', false)
            ->assertSee('href="'.route('tokens.index').'"', false)
            ->assertSee('href="'.route('token-categories.index').'"', false)
            ->assertDontSee('href="'.route('portal.tokens.index').'"', false);
        $this->get(route('portal.dashboard'))->assertForbidden();
        $this->get(route('portal.password.edit'))->assertForbidden();
    }

    /** @return array{User, Company, Agency} */
    private function portalAccount(string $kind = 'agency'): array
    {
        $company = Company::create(['name' => 'Harbour Company', 'is_active' => true]);
        $agency = Agency::create(['name' => 'Dhaka Agency', 'is_active' => true]);
        $role = Role::firstOrCreate(['name' => $kind], ['label' => ucfirst($kind)]);
        $user = User::factory()->create([
            'role_id' => $role->id,
            'agency_id' => $kind === 'agency' ? $agency->id : null,
            'company_id' => $kind === 'company' ? $company->id : null,
            'is_active' => true,
        ]);

        return [$user, $company, $agency];
    }

    private function token(User $user, Company $company, Agency $agency): Token
    {
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);

        return Token::create([
            'token_number' => 'DLS-12345678', 'company_id' => $company->id, 'agency_id' => $agency->id,
            'token_category_id' => $category->id, 'received_on' => today(), 'demanded_workers' => 12,
            'boesl_status' => 'pending', 'file_status' => 'pending', 'submitted_via' => 'portal',
            'created_by' => $user->id, 'updated_by' => $user->id, 'remarks' => 'Private staff remarks',
        ]);
    }
}
