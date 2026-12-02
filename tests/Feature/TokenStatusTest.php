<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\TokenStatusHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Company $company;

    private Agency $agency;

    private TokenCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superAdmin = $this->user('super-admin', 'Super Sadia');
        $this->company = Company::create(['name' => 'Brunei Harbour Services']);
        $this->agency = Agency::create(['name' => 'Dhaka Workforce Agency']);
        $this->category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS']);
    }

    public function test_form_offers_the_new_options_separately_and_no_agent_field(): void
    {
        $page = $this->actingAs($this->superAdmin)->get(route('tokens.edit', $this->token()))->assertOk();

        $html = $page->getContent();
        preg_match('/name="boesl_status">(.*?)<\/select>/s', $html, $boesl);
        preg_match('/name="file_status" data-token-status>(.*?)<\/select>/s', $html, $status);
        $this->assertSame(['pending', 'sent', 'rejected', 'returned'], $this->optionValues($boesl[1]));
        $this->assertSame(['pending', 'approved', 'rejected', 'returned'], $this->optionValues($status[1]));
        $page->assertSeeText('Token Status');
        $page->assertSee('name="status_note"', false);
        $page->assertDontSee('name="agent_name"', false);
        $page->assertDontSeeText('Agent / Representative');
        $page->assertDontSee('not-required', false);
    }

    public function test_boesl_status_reads_sent_to_boesl_in_the_list_and_the_edit_form(): void
    {
        $token = $this->token();
        $token->update(['boesl_status' => 'sent']);

        $list = $this->actingAs($this->superAdmin)->get(route('tokens.index'))->assertOk();
        $list->assertSee('aria-label="BOESL status: Sent to BOESL">Sent to BOESL</span>', false);
        $list->assertDontSee('Token Pending', false);
        $this->assertSame(['pending', 'sent', 'rejected', 'returned'], $this->optionValues(explode('</select>', explode('id="boesl-filter" name="boesl_status">', $list->getContent())[1])[0]));
        $list->assertSee('<option value="sent" >Sent to BOESL</option>', false);

        $form = $this->actingAs($this->superAdmin)->get(route('tokens.edit', $token))->assertOk();
        preg_match('/name="boesl_status">(.*?)<\/select>/s', $form->getContent(), $boesl);
        $this->assertSame(['Pending', 'Sent to BOESL', 'Rejected', 'Returned'], array_map('trim', array_map('strip_tags', preg_split('/<\/option>/', trim($boesl[1]), -1, PREG_SPLIT_NO_EMPTY))));

        $this->actingAs($this->user('viewer'))->get(route('tokens.show', $token))->assertSeeTextInOrder(['Send to BOESL', 'Sent to BOESL']);
    }

    public function test_new_tokens_start_pending_for_both_statuses(): void
    {
        $this->actingAs($this->superAdmin)->post(route('tokens.store'), $this->payload())->assertRedirect();

        $token = Token::sole();
        $this->assertSame('pending', $token->boesl_status);
        $this->assertSame('pending', $token->file_status);
    }

    public function test_rejected_or_returned_needs_a_note_and_the_change_is_in_the_history(): void
    {
        $token = $this->token();

        $this->actingAs($this->superAdmin)->from(route('tokens.edit', $token))->put(route('tokens.update', $token), $this->payload(['file_status' => 'rejected']))
            ->assertSessionHasErrors(['status_note' => 'Add a note saying why the token is rejected or returned.']);
        $this->assertSame('pending', $token->fresh()->file_status);

        $this->actingAs($this->superAdmin)->put(route('tokens.update', $token), $this->payload(['file_status' => 'returned', 'boesl_status' => 'sent', 'status_note' => 'Demand letter unsigned']))
            ->assertSessionHasNoErrors();

        $token->refresh();
        $this->assertSame('returned', $token->file_status);
        $this->assertSame('sent', $token->boesl_status);
        $this->assertDatabaseHas('token_status_histories', ['token_id' => $token->id, 'field' => 'file_status', 'previous_value' => 'pending', 'new_value' => 'returned', 'note' => 'Demand letter unsigned', 'changed_by' => $this->superAdmin->id]);
        $this->assertDatabaseHas('token_status_histories', ['token_id' => $token->id, 'field' => 'boesl_status', 'previous_value' => 'pending', 'new_value' => 'sent', 'note' => null]);

        // Saving again without changing the status needs no new note and adds no history.
        $this->actingAs($this->superAdmin)->put(route('tokens.update', $token), $this->payload(['file_status' => 'returned', 'boesl_status' => 'sent', 'remarks' => 'Checked']))->assertSessionHasNoErrors();
        $this->assertSame(2, TokenStatusHistory::count());
    }

    public function test_status_history_is_visible_to_everyone_on_the_token_page_and_pop_up(): void
    {
        $token = $this->token();
        $this->actingAs($this->superAdmin)->put(route('tokens.update', $token), $this->payload(['file_status' => 'approved']));

        foreach (['viewer' => 'tokens.show', 'data-entry' => 'tokens.show', 'administrator' => 'tokens.edit'] as $role => $page) {
            $user = $this->user($role);
            $this->actingAs($user)->get(route($page, $token))->assertOk()
                ->assertSeeTextInOrder(['Status History', 'Token status:', 'Pending', 'Approved', 'Super Sadia']);
            $this->actingAs($user)->get(route('tokens.modal', $token))->assertOk()
                ->assertSeeTextInOrder(['Status history', 'Token status:', 'Pending', 'Approved']);
        }
    }

    public function test_cancelling_records_the_reason_in_the_history_and_keeps_the_status_locked(): void
    {
        $token = $this->token();

        $this->actingAs($this->superAdmin)->post(route('tokens.cancel', $token), ['reason' => 'Duplicate file']);

        $this->assertDatabaseHas('token_status_histories', ['token_id' => $token->id, 'field' => 'file_status', 'new_value' => 'cancelled', 'note' => 'Duplicate file']);
        $this->actingAs($this->superAdmin)->put(route('tokens.update', $token), $this->payload(['file_status' => 'approved']));
        $this->assertSame('cancelled', $token->fresh()->file_status);
    }

    public function test_old_values_are_rejected(): void
    {
        $token = $this->token();

        $this->actingAs($this->superAdmin)->put(route('tokens.update', $token), $this->payload(['boesl_status' => 'not-required', 'file_status' => 'active']))
            ->assertSessionHasErrors(['boesl_status', 'file_status']);
    }

    public function test_every_admin_can_open_the_audit_trail(): void
    {
        $this->actingAs($this->user('administrator'))->get(route('audit.index'))->assertOk();
        $this->actingAs($this->superAdmin)->get(route('audit.index'))->assertOk();
        $this->actingAs($this->user('data-entry'))->get(route('audit.index'))->assertForbidden();
        $this->actingAs($this->user('administrator'))->get(route('dashboard'))->assertSee('href="'.route('audit.index').'"', false);
    }

    private function optionValues(string $html): array
    {
        preg_match_all('/<option value="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    private function user(string $role, ?string $name = null): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role], ['label' => ucwords(str_replace('-', ' ', $role))])->id] + ($name ? ['name' => $name] : []));
    }

    private function token(): Token
    {
        return Token::create([
            'token_number' => 'BHC-2608-00001', 'token_category_id' => $this->category->id, 'company_id' => $this->company->id,
            'agency_id' => $this->agency->id, 'received_on' => '2026-08-30', 'demanded_workers' => 60, 'approved_workers' => 40,
            'boesl_status' => 'pending', 'visa_status' => 'pending', 'file_status' => 'pending',
            'created_by' => $this->superAdmin->id, 'updated_by' => $this->superAdmin->id,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'company_id' => $this->company->id, 'agency_id' => $this->agency->id, 'token_category_id' => $this->category->id,
            'received_on' => '2026-08-30', 'demanded_workers' => 60, 'approved_workers' => 40,
            'boesl_status' => 'pending', 'visa_status' => 'pending', 'file_status' => 'pending',
        ];
    }
}
