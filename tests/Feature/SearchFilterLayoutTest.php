<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SearchFilterLayoutTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<int, string>  $fieldNames
     */
    #[DataProvider('registerFilterPages')]
    public function test_register_page_renders_aligned_filter_controls_for_every_supported_field(string $path, string $gridClass, array $fieldNames): void
    {
        $role = Role::create(['name' => 'super-admin', 'label' => 'Super Administrator']);
        $administrator = User::factory()->create(['role_id' => $role->id]);

        $response = $this->actingAs($administrator)->get($path);

        $response->assertSee('class="'.$gridClass.'"', false);
        foreach ($fieldNames as $fieldName) {
            $response->assertSee('name="'.$fieldName.'"', false);
        }
    }

    public static function registerFilterPages(): array
    {
        return [
            'tokens' => ['/tokens', 'filter-grid', ['q', 'company_name', 'agency_name', 'category_id', 'created_by', 'holder_id', 'boesl_status', 'bhc_number', 'from_date', 'to_date', 'pre_selected']],
            'workers' => ['/workers', 'filter-grid', ['q', 'bhc_no', 'linked', 'flight_on', 'flight_from', 'flight_to', 'flight_status', 'registered', 'ic', 'insurance']],
            'companies' => ['/companies', 'filter-grid filter-grid-compact', ['q']],
            'agencies' => ['/agencies', 'filter-grid filter-grid-compact', ['q']],
            'audit' => ['/audit', 'filter-grid', ['q', 'user_id', 'module', 'action', 'record_id', 'from_date', 'to_date']],
        ];
    }

    #[DataProvider('liveFilterPages')]
    public function test_list_filters_update_their_own_results(string $role, string $route, string $resultsId): void
    {
        $agency = Agency::create(['name' => 'Dhaka Workforce Agency', 'is_active' => true]);
        $user = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true,
            'agency_id' => $role === 'agency' ? $agency->id : null,
        ]);

        $html = $this->actingAs($user)->get(route($route))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<form[^>]*action="'.preg_quote(route($route), '/').'"[^>]*data-live-filter="'.$resultsId.'"/', $html);
        $this->assertSame(1, substr_count($html, 'id="'.$resultsId.'"'));
        $this->assertStringContainsString('<table', explode('id="'.$resultsId.'"', $html)[1]);
        $this->assertStringContainsString('data-filter-clear', $html);
        $this->assertStringContainsString('data-live-filter-status', $html);
        $this->assertSame(1, substr_count($html, 'assets/js/table-filters.js'));
        $this->assertStringContainsString('type="submit"', explode('</form>', explode('data-live-filter=', $html)[1])[0]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function liveFilterPages(): array
    {
        return [
            'audit' => ['super-admin', 'audit.index', 'audit-results'],
            'companies' => ['super-admin', 'companies.index', 'master-results'],
            'agencies' => ['super-admin', 'agencies.index', 'master-results'],
            'agency users' => ['super-admin', 'portal-users.index', 'portal-user-results'],
            'agency tokens' => ['agency', 'portal.tokens.index', 'portal-token-results'],
        ];
    }

    public function test_token_company_and_agency_filters_accept_partial_names(): void
    {
        $role = Role::create(['name' => 'super-admin', 'label' => 'Super Administrator']);
        $administrator = User::factory()->create(['role_id' => $role->id]);
        $matchingCompany = Company::create(['name' => 'Brunei Harbour Services']);
        $matchingAgency = Agency::create(['name' => 'Dhaka Workforce Agency']);
        $otherCompany = Company::create(['name' => 'Riverside Industries']);
        $otherAgency = Agency::create(['name' => 'Global Staffing Agency']);
        $category = TokenCategory::create(['name' => 'Demand Letter', 'code' => 'DL']);
        Token::create([
            'token_number' => 'BHC-2608-00001',
            'token_category_id' => $category->id,
            'company_id' => $matchingCompany->id,
            'agency_id' => $matchingAgency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 10,
            'created_by' => $administrator->id,
        ]);
        Token::create([
            'token_number' => 'BHC-2608-00002',
            'token_category_id' => $category->id,
            'company_id' => $otherCompany->id,
            'agency_id' => $otherAgency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 10,
            'created_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->get(route('tokens.index', [
            'company_name' => 'Harbour',
            'agency_name' => 'Dhaka',
        ]));

        $response->assertSeeText('BHC-2608-00001');
        $response->assertDontSeeText('BHC-2608-00002');
    }

    public function test_token_company_and_agency_filters_render_as_search_inputs(): void
    {
        $role = Role::create(['name' => 'super-admin', 'label' => 'Super Administrator']);
        $administrator = User::factory()->create(['role_id' => $role->id]);

        $response = $this->actingAs($administrator)->get(route('tokens.index'));

        $response->assertSee('name="company_name" type="search"', false);
        $response->assertSee('list="company-filter-options"', false);
        $response->assertSee('name="agency_name" type="search"', false);
        $response->assertSee('list="agency-filter-options"', false);
    }

    public function test_company_search_finds_legacy_contact_fields(): void
    {
        $this->seed();
        $administrator = User::where('email', 'mission.bandarseribegawan@mofa.gov.bd')->firstOrFail();

        $response = $this->actingAs($administrator)->get('/companies?q=atkperpetual%40gmail.com');

        $response->assertSee('ATK Perpetual Sdn Bhd');
    }

    public function test_agency_search_finds_legacy_contact_fields(): void
    {
        $this->seed();
        $administrator = User::where('email', 'mission.bandarseribegawan@mofa.gov.bd')->firstOrFail();

        $response = $this->actingAs($administrator)->get('/agencies?q=%2B6738212701');

        $response->assertSee('Marya Indra AzZahra Employment Agency');
    }

    public function test_worker_search_finds_a_reference_number_without_separators(): void
    {
        $role = Role::create(['name' => 'super-admin', 'label' => 'Super Administrator']);
        $administrator = User::factory()->create(['role_id' => $role->id]);
        $company = Company::create(['name' => 'Brunei Harbour Services']);
        $agency = Agency::create(['name' => 'Dhaka Workforce Agency']);
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS']);
        $matchingToken = Token::create([
            'token_number' => 'REF-2026/001',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 2,
            'created_by' => $administrator->id,
        ]);
        $otherToken = Token::create([
            'token_number' => 'REF-2026/002',
            'token_category_id' => $category->id,
            'company_id' => $company->id,
            'agency_id' => $agency->id,
            'received_on' => '2026-08-30',
            'demanded_workers' => 2,
            'created_by' => $administrator->id,
        ]);
        Worker::create([
            'token_id' => $matchingToken->id,
            'full_name' => 'Matching Worker',
            'passport_number' => 'BA0123456',
            'created_by' => $administrator->id,
        ]);
        Worker::create([
            'token_id' => $otherToken->id,
            'full_name' => 'Other Worker',
            'passport_number' => 'BA0654321',
            'created_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->get(route('workers.index', ['q' => 'REF2026001']));

        $response->assertSeeText('Matching Worker');
        $response->assertDontSeeText('Other Worker');
    }
}
