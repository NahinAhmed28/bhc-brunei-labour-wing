<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\Models\Worker;
use App\Services\ApplicantTokenResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkerMultiTokenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role_id' => Role::create(['name' => 'administrator', 'label' => 'Administrator'])->id]);
        $this->company = Company::create(['name' => 'Brunei Harbour Services']);
        $this->agency = Agency::create(['name' => 'Dhaka Workforce Agency']);
    }

    public function test_several_tokens_of_one_company_link_to_the_newest_in_the_preferred_category(): void
    {
        $olderVa = $this->token('VA-1', 'VA', '2026-01-10');
        $newerVa = $this->token('VA-2', 'VA', '2026-03-10');
        $resolver = app(ApplicantTokenResolver::class);
        $this->assertSame($newerVa->id, $resolver->resolve('BHC-156/2026; 13/03/2026', 'Brunei Harbour Services'));

        $demand = $this->token('DL-1', 'DLS', '2025-12-01');
        $this->assertSame($demand->id, app(ApplicantTokenResolver::class)->resolve('156/26', null));
        $this->assertNotNull($olderVa);
    }

    public function test_a_different_company_prefers_the_workers_own_company(): void
    {
        $this->token('VA-1', 'VA', '2026-03-10');
        $other = $this->token('VA-9', 'VA', '2026-01-01', Company::create(['name' => 'Riverside Industries']));

        $this->assertSame($other->id, app(ApplicantTokenResolver::class)->resolve('156/2026', 'Riverside Industries'));
    }

    public function test_cleanup_links_workers_whose_bhc_number_has_several_tokens(): void
    {
        $this->token('VA-1', 'VA', '2026-01-10');
        $newest = $this->token('VA-2', 'VA', '2026-03-10');
        $worker = $this->worker(['token_id' => null, 'source_bhc_no' => 'BHC: 156/2026']);

        $this->artisan('workers:clean-bhc-numbers', ['--apply' => true])->assertSuccessful();

        $this->assertSame($newest->id, $worker->fresh()->token_id);
    }

    public function test_every_token_of_the_bhc_number_is_a_link_on_the_list_view_pop_up_and_edit_page(): void
    {
        $first = $this->token('VA-1', 'VA', '2026-01-10');
        $second = $this->token('VA-2', 'VA', '2026-03-10');
        $worker = $this->worker(['token_id' => $second->id]);

        $pages = [
            'list' => route('workers.index'),
            'view' => route('workers.show', $worker),
            'pop-up' => route('workers.modal', $worker),
            'edit' => route('workers.edit', $worker),
        ];
        foreach ($pages as $page => $url) {
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('data-token-links="2"', $html, $page);
            foreach ([$first, $second] as $token) {
                $this->assertStringContainsString('href="'.route('tokens.show', $token).'" target="_blank"', $html, $page.' links '.$token->token_number);
            }
            // The linked token is listed first.
            $this->assertLessThan(strpos($html, '>VA-1<'), strpos($html, '>VA-2<'), $page);
        }
    }

    private function token(string $number, string $category, string $receivedOn, ?Company $company = null): Token
    {
        return Token::create([
            'token_number' => $number, 'bhc_number' => 'BHC-156/2026',
            'token_category_id' => TokenCategory::firstOrCreate(['code' => $category], ['name' => $category])->id,
            'company_id' => ($company ?? $this->company)->id, 'agency_id' => $this->agency->id,
            'received_on' => $receivedOn, 'demanded_workers' => 50, 'boesl_status' => 'pending', 'visa_status' => 'pending',
            'file_status' => 'active', 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id,
        ]);
    }

    private function worker(array $attributes): Worker
    {
        return Worker::create($attributes + [
            'full_name' => 'Nur Rahman', 'passport_number' => 'BA0123456', 'nationality' => 'Bangladeshi',
            'tracking_status' => 'pending', 'visa_status' => 'pending', 'flight_status' => 'pending', 'insurance_status' => 'pending',
            'ic_status' => 'pending', 'medical_status' => 'pending', 'boesl_status' => 'pending',
            'created_by' => $this->admin->id, 'updated_by' => $this->admin->id,
        ]);
    }
}
