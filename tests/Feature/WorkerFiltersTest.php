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
use Tests\TestCase;

class WorkerFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Token $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role_id' => Role::create(['name' => 'administrator', 'label' => 'Administrator'])->id]);
        $this->token = Token::create([
            'token_number' => 'BHC260800001', 'bhc_number' => 'BHC-610/2025',
            'token_category_id' => TokenCategory::create(['name' => 'Labour', 'code' => 'LAB', 'display_order' => 1])->id,
            'company_id' => Company::create(['name' => 'Brunei Harbour Services'])->id,
            'agency_id' => Agency::create(['name' => 'Dhaka Workforce Agency'])->id,
            'received_on' => '2026-08-30', 'demanded_workers' => 12, 'boesl_status' => 'pending', 'visa_status' => 'pending',
            'file_status' => 'active', 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id,
        ]);
    }

    public function test_flight_date_range_and_specific_date(): void
    {
        $this->worker('Early Flyer', ['flight_date' => '2026-10-01']);
        $this->worker('Middle Flyer', ['flight_date' => '2026-10-15']);
        $this->worker('Late Flyer', ['flight_date' => '2026-11-30']);

        $this->list(['flight_from' => '2026-10-10', 'flight_to' => '2026-11-01'])->assertSeeText('Middle Flyer')->assertDontSeeText('Early Flyer')->assertDontSeeText('Late Flyer');
        $this->list(['flight_on' => '2026-11-30'])->assertSeeText('Late Flyer')->assertDontSeeText('Middle Flyer');
        $this->actingAs($this->admin)->getJson(route('workers.index', ['flight_from' => '2026-11-01', 'flight_to' => '2026-10-01']))
            ->assertStatus(422)->assertJsonPath('errors.flight_to.0', 'Flight date "to" must be on or after "from".');
    }

    public function test_ic_insurance_and_registered_yes_and_pending(): void
    {
        $this->worker('Done Worker', ['ic_status' => 'received', 'insurance_status' => 'received', 'registration_date' => '2026-09-01']);
        $this->worker('Waiting Worker');

        $this->list(['ic' => 'yes'])->assertSeeText('Done Worker')->assertDontSeeText('Waiting Worker');
        $this->list(['ic' => 'pending'])->assertSeeText('Waiting Worker')->assertDontSeeText('Done Worker');
        $this->list(['insurance' => 'yes'])->assertSeeText('Done Worker')->assertDontSeeText('Waiting Worker');
        $this->list(['insurance' => 'pending'])->assertSeeText('Waiting Worker')->assertDontSeeText('Done Worker');
        $this->list(['registered' => 'yes'])->assertSeeText('Done Worker')->assertDontSeeText('Waiting Worker');
        $this->list(['registered' => 'pending'])->assertSeeText('Waiting Worker')->assertDontSeeText('Done Worker');
    }

    public function test_linked_filter_and_bhc_number_column_and_filter(): void
    {
        $linked = $this->worker('Linked Worker');
        $this->worker('Loose Worker', ['token_id' => null, 'source_bhc_no' => 'BHC-777/2025', 'passport_number' => 'BB0000002']);

        $page = $this->list(['linked' => 'yes']);
        $page->assertSeeText('Linked Worker')->assertDontSeeText('Loose Worker');
        // The BHC No. column links linked workers to their token, opening in a new tab.
        $page->assertSee('href="'.route('tokens.show', $this->token).'"', false);
        $page->assertSeeInOrder(['data-worker-bhc', 'BHC-610/2025'], false);

        $this->list(['linked' => 'no'])->assertSeeText('Loose Worker')->assertSeeText('Not linked')->assertDontSeeText('Linked Worker');
        $this->list(['bhc_no' => '610/25'])->assertSeeText('Linked Worker')->assertDontSeeText('Loose Worker');
        $this->list(['bhc_no' => 'BHC610'])->assertSeeText('Linked Worker');
        $this->list(['bhc_no' => '777'])->assertSeeText('Loose Worker')->assertDontSeeText('Linked Worker');
        $this->assertNotNull($linked);
    }

    public function test_live_search_returns_the_results_table_as_json(): void
    {
        $this->worker('Rahim Uddin');
        $this->worker('Karim Mia', ['passport_number' => 'BB0000003']);

        $response = $this->actingAs($this->admin)->getJson(route('workers.index', ['q' => 'Rahim']));

        $response->assertOk()->assertJsonPath('matching_count', '1');
        $this->assertStringContainsString('Rahim Uddin', $response->json('html'));
        $this->assertStringNotContainsString('Karim Mia', $response->json('html'));
        $this->assertStringContainsString('data-row-href', $response->json('html'));
    }

    public function test_visa_status_filter_is_gone_and_the_page_loads_the_live_filter_script(): void
    {
        $page = $this->list([]);

        $page->assertDontSee('name="visa_status"', false);
        $page->assertSee('assets/js/worker-filters.js', false);
        $page->assertSee('id="worker-filter-form"', false);
        // Filters apply on their own: no visible Apply button, and the page says so.
        $page->assertSee('<button class="visually-hidden" type="submit" tabindex="-1">Apply filters</button>', false);
        $page->assertSeeText('The table updates as soon as you type or change a filter.');
    }

    public function test_mark_registered_is_its_own_column_and_returns_to_the_same_list(): void
    {
        $pending = $this->worker('Pending Worker');
        $this->worker('Registered Worker', ['registration_date' => '2026-09-01']);

        $page = $this->list([]);
        $page->assertSeeTextInOrder(['Registration Date', 'Mark Registered', 'IC / Insurance']);
        $page->assertDontSee('<th>Status</th>', false);
        $page->assertSee('action="'.route('workers.mark-registered', $pending).'"', false);
        $page->assertSee('name="return_to" value="list"', false);
        $page->assertSeeText('Registered');
        $page->assertDontSeeText('Edit / Mark Reg.');

        $listUrl = route('workers.index', ['registered' => 'pending', 'page' => 1]);
        $this->actingAs($this->admin)->from($listUrl)->post(route('workers.mark-registered', $pending), ['return_to' => 'list'])
            ->assertRedirect($listUrl)->assertSessionHas('success', 'Pending Worker marked as registered.');
        $this->assertNotNull($pending->fresh()->registration_date);

        // From the worker page (no return_to) it still goes back to the worker page.
        $other = $this->worker('Third Worker');
        $this->actingAs($this->admin)->post(route('workers.mark-registered', $other))->assertRedirect(route('workers.show', $other));
    }

    public function test_viewers_see_the_registration_state_without_a_button(): void
    {
        $pending = $this->worker('Pending Worker');
        $viewer = User::factory()->create(['role_id' => Role::create(['name' => 'viewer', 'label' => 'Viewer'])->id]);

        $page = $this->actingAs($viewer)->get(route('workers.index'))->assertOk();

        $page->assertDontSee('action="'.route('workers.mark-registered', $pending).'"', false);
        $page->assertSeeInOrder(['data-worker-mark-registered', 'Pending'], false);
    }

    private function list(array $query)
    {
        return $this->actingAs($this->admin)->get(route('workers.index', $query))->assertOk();
    }

    private static int $passport = 10;

    private function worker(string $name, array $attributes = []): Worker
    {
        return Worker::create($attributes + [
            'token_id' => $this->token->id, 'full_name' => $name, 'passport_number' => 'BA'.str_pad((string) self::$passport++, 7, '0', STR_PAD_LEFT),
            'nationality' => 'Bangladeshi', 'tracking_status' => 'pending', 'visa_status' => 'pending', 'flight_status' => 'pending',
            'insurance_status' => 'pending', 'ic_status' => 'pending', 'medical_status' => 'pending', 'boesl_status' => 'pending',
            'created_by' => $this->admin->id, 'updated_by' => $this->admin->id,
        ]);
    }
}
