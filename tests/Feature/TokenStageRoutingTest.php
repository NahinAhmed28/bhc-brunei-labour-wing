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
use App\TokenActivityEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TokenStageRoutingTest extends TestCase
{
    use RefreshDatabase;

    private const NOT_RECEIVED = 'Receive this token before editing it.';

    private const ALREADY_RECEIVED = 'This token has already been received, so its review is closed.';

    /** @return array<string, array{string, bool}> How the token was submitted, and whether it counts as received. */
    public static function tokens(): array
    {
        return [
            'portal submission not received' => ['portal', false],
            'staff token resubmitted by the agency' => ['staff', false],
            'portal submission received' => ['portal', true],
            'staff-created token' => ['staff', true],
        ];
    }

    /** @return array<string, array{string, string, bool}> */
    public static function adminRolesAndTokens(): array
    {
        return self::forRoles('administrator', 'super-admin');
    }

    /** @return array<string, array{string, string, bool}> */
    public static function otherStaffRolesAndTokens(): array
    {
        return self::forRoles('viewer', 'data-entry');
    }

    #[DataProvider('tokens')]
    public function test_list_and_popup_edit_links_open_the_page_for_the_tokens_stage(string $submittedVia, bool $received): void
    {
        $token = $this->token($submittedVia, $received);
        $expected = 'href="'.route($received ? 'tokens.edit' : 'tokens.show', $token).'"';
        $other = 'href="'.route($received ? 'tokens.show' : 'tokens.edit', $token).'"';
        $this->actingAs($this->user('administrator'));

        $list = $this->get(route('tokens.index'));
        $popup = $this->get(route('tokens.modal', $token));
        $filteredList = $this->getJson(route('tokens.index'))->assertOk()->json('html');

        $list->assertSee($expected, false)->assertDontSee($other, false);
        $popup->assertSee($expected, false)->assertDontSee($other, false);
        $this->assertStringContainsString($expected, $filteredList);
        $this->assertStringNotContainsString($other, $filteredList);
    }

    #[DataProvider('adminRolesAndTokens')]
    public function test_administrators_are_sent_to_the_one_page_for_the_tokens_stage(string $role, string $submittedVia, bool $received): void
    {
        $token = $this->token($submittedVia, $received);
        [$page, $otherPage] = $received ? ['tokens.edit', 'tokens.show'] : ['tokens.show', 'tokens.edit'];
        $this->actingAs($this->user($role));

        $redirected = $this->get(route($otherPage, $token));
        $served = $this->get(route($page, $token));

        $redirected->assertFound()->assertRedirect(route($page, $token));
        $served->assertOk();
        $this->assertStringContainsString('no-store', (string) $served->headers->get('Cache-Control'));
    }

    #[DataProvider('adminRolesAndTokens')]
    public function test_messages_survive_the_redirect_to_the_other_page(string $role, string $submittedVia, bool $received): void
    {
        $token = $this->token($submittedVia, $received);
        $wrongPage = route($received ? 'tokens.show' : 'tokens.edit', $token);
        $pageText = $received ? 'Edit Token Submission' : 'Application review';
        $this->actingAs($this->user($role))->followingRedirects()->from($wrongPage);

        $sent = $this->post(route('tokens.feedback.store', $token), ['message' => 'Send a clearer letter']);
        $refused = $this->followingRedirects()->from($wrongPage)->post(route('tokens.feedback.store', $token), ['message' => '']);

        $sent->assertSeeText($pageText)->assertSeeText('Feedback sent.');
        $refused->assertSeeText($pageText)->assertSeeText('The message field is required.');
    }

    public function test_creating_a_staff_token_opens_its_edit_page(): void
    {
        $this->actingAs($this->user('administrator'));

        $response = $this->post(route('tokens.store'), [
            'company_id' => $this->company()->id, 'agency_id' => $this->agency()->id, 'token_category_id' => $this->category()->id,
            'received_on' => '2026-12-01', 'demanded_workers' => 10, 'boesl_status' => 'pending', 'file_status' => 'pending',
        ]);

        $token = Token::sole();
        $response->assertRedirect(route('tokens.edit', $token));
        $this->get(route('tokens.edit', $token))->assertSeeText('Token created. Printable PDF is ready.');
    }

    #[DataProvider('otherStaffRolesAndTokens')]
    public function test_other_staff_keep_the_details_page_at_every_stage(string $role, string $submittedVia, bool $received): void
    {
        $token = $this->token($submittedVia, $received);
        $this->actingAs($this->user($role));

        $details = $this->get(route('tokens.show', $token));
        $edit = $this->get(route('tokens.edit', $token));

        $details->assertOk()->assertSeeText($token->token_number)->assertDontSeeText('Application review');
        $this->assertStringNotContainsString('no-store', (string) $details->headers->get('Cache-Control'));
        $edit->assertForbidden();
    }

    #[TestWith(['portal'])]
    #[TestWith(['staff'])]
    public function test_receiving_opens_the_edit_page(string $submittedVia): void
    {
        $token = $this->token($submittedVia, false);
        $administrator = $this->user('administrator');

        $response = $this->actingAs($administrator)->post(route('tokens.receive', $token));

        $response->assertRedirect(route('tokens.edit', $token))->assertSessionHas('success', 'Portal submission received.');
        $this->assertNotNull($token->fresh()->received_at);
        $this->assertSame($administrator->id, $token->fresh()->current_holder_id);
    }

    public function test_receiving_by_script_returns_the_edit_page_address(): void
    {
        $token = $this->token('portal', false);

        $response = $this->actingAs($this->user('administrator'))->postJson(route('tokens.receive', $token));

        $response->assertOk()->assertExactJson(['redirect' => route('tokens.edit', $token)]);
        $this->assertNotNull($token->fresh()->received_at);
        $this->get(route('tokens.edit', $token))->assertSeeText('Portal submission received.');
    }

    #[TestWith(['portal'])]
    #[TestWith(['staff'])]
    public function test_a_received_token_is_not_received_again(string $submittedVia): void
    {
        $token = $this->token($submittedVia, true);
        $before = $token->fresh()->getAttributes();
        $this->actingAs($this->user('administrator'));

        $browser = $this->post(route('tokens.receive', $token));
        $browser->assertRedirect(route('tokens.edit', $token))->assertSessionHasErrors(['token' => self::ALREADY_RECEIVED]);

        $script = $this->postJson(route('tokens.receive', $token));
        $script->assertConflict()->assertExactJson(['message' => self::ALREADY_RECEIVED, 'redirect' => route('tokens.edit', $token)]);
        $this->assertNothingSaved($token, $before);
    }

    #[TestWith(['portal'])]
    #[TestWith(['staff'])]
    public function test_a_token_that_is_not_received_refuses_edits(string $submittedVia): void
    {
        $token = $this->token($submittedVia, false);
        $before = $token->fresh()->getAttributes();
        $payload = $this->editPayload($token);
        $this->actingAs($this->user('administrator'));

        $browser = $this->put(route('tokens.update', $token), $payload);
        $browser->assertRedirect(route('tokens.show', $token))->assertSessionHasErrors(['token' => self::NOT_RECEIVED]);

        $script = $this->putJson(route('tokens.update', $token), $payload);
        $script->assertConflict()->assertExactJson(['message' => self::NOT_RECEIVED, 'redirect' => route('tokens.show', $token)]);
        $this->assertNothingSaved($token, $before);
    }

    #[TestWith(['portal'])]
    #[TestWith(['staff'])]
    public function test_a_token_that_is_not_received_refuses_staff_documents(string $submittedVia): void
    {
        Storage::fake('local');
        $token = $this->token($submittedVia, false);
        $letter = Document::create([
            'token_id' => $token->id, 'type' => 'demand-letter', 'collection_key' => '11111111-1111-4111-8111-111111111111', 'version' => 1,
            'original_name' => 'demand.pdf', 'path' => 'documents/demand.pdf', 'mime_type' => 'application/pdf', 'size' => 1024, 'uploaded_by' => $token->created_by,
        ]);
        $before = $token->fresh()->getAttributes();
        $this->actingAs($this->user('administrator'));

        $upload = $this->post(route('tokens.documents.store', $token), ['type' => 'confirmation-letter', 'file' => $this->pdf('confirmation.pdf')]);
        $upload->assertRedirect(route('tokens.show', $token))->assertSessionHasErrors(['token' => self::NOT_RECEIVED]);

        $replacement = $this->put(route('tokens.documents.update', [$token, $letter]), ['type' => 'demand-letter', 'file' => $this->pdf('demand-v2.pdf')]);
        $replacement->assertRedirect(route('tokens.show', $token))->assertSessionHasErrors(['token' => self::NOT_RECEIVED]);

        $this->assertSame([$letter->id], Document::withTrashed()->pluck('id')->all());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNothingSaved($token, $before);
    }

    #[TestWith(['portal', 'save'])]
    #[TestWith(['portal', 'approve'])]
    #[TestWith(['portal', 'return'])]
    #[TestWith(['portal', 'reject'])]
    #[TestWith(['staff', 'approve'])]
    public function test_a_received_token_refuses_a_review(string $submittedVia, string $decision): void
    {
        $token = $this->token($submittedVia, true);
        $before = $token->fresh()->getAttributes();
        $this->actingAs($this->user('super-admin'));

        $browser = $this->put(route('tokens.review.update', $token), $this->reviewPayload($decision));
        $browser->assertRedirect(route('tokens.edit', $token))->assertSessionHasErrors(['token' => self::ALREADY_RECEIVED]);

        $script = $this->putJson(route('tokens.review.update', $token), $this->reviewPayload($decision));
        $script->assertConflict()->assertExactJson(['message' => self::ALREADY_RECEIVED, 'redirect' => route('tokens.edit', $token)]);
        $this->assertNothingSaved($token, $before);
    }

    public function test_an_edit_is_refused_when_the_agency_resubmits_while_it_is_being_saved(): void
    {
        $token = $this->token('portal', true);
        $before = $token->fresh()->getAttributes();
        $payload = $this->editPayload($token);
        $this->actingAs($this->user('administrator'));
        $this->changeAfterTheStageCheck($token, ['received_at' => null]);

        $response = $this->followingRedirects()->from(route('tokens.edit', $token))->put(route('tokens.update', $token), $payload);

        $response->assertSeeText('Application review')->assertSeeText(self::NOT_RECEIVED);
        $this->assertNothingSaved($token, ['received_at' => null] + $before);
    }

    public function test_a_staff_document_is_refused_when_the_agency_resubmits_while_it_is_being_saved(): void
    {
        Storage::fake('local');
        $token = $this->token('portal', true);
        $this->actingAs($this->user('administrator'));
        $this->changeAfterTheStageCheck($token, ['received_at' => null]);

        $response = $this->followingRedirects()->from(route('tokens.edit', $token))
            ->post(route('tokens.documents.store', $token), ['type' => 'confirmation-letter', 'file' => $this->pdf('letter.pdf')]);

        $response->assertSeeText(self::NOT_RECEIVED);
        $this->assertDatabaseEmpty('documents');
        Storage::disk('local')->assertEmpty();
    }

    public function test_the_edit_page_shows_the_creator_and_recommended_workers(): void
    {
        $token = $this->token('portal', true);
        $token->update(['recommended_workers' => 2]);

        $this->actingAs($this->user('administrator'))->get(route('tokens.edit', $token))
            ->assertSeeText('Created by '.$token->creator->name)->assertSeeText('Recommended workers: 2');
    }

    public function test_a_review_is_refused_when_the_token_is_received_while_it_is_being_saved(): void
    {
        $token = $this->token('portal', false);
        $before = $token->fresh()->getAttributes();
        $this->actingAs($this->user('administrator'));
        $this->changeAfterTheStageCheck($token, ['received_at' => '2026-12-02 09:00:00']);

        $response = $this->followingRedirects()->from(route('tokens.show', $token))->put(route('tokens.review.update', $token), $this->reviewPayload('approve'));

        $response->assertSeeText('Edit Token Submission')->assertSeeText(self::ALREADY_RECEIVED);
        $this->assertNothingSaved($token, ['received_at' => '2026-12-02 09:00:00'] + $before);
    }

    #[TestWith(['portal'])]
    #[TestWith(['staff'])]
    public function test_the_edit_page_returns_to_the_list_and_never_links_to_the_review_page(string $submittedVia): void
    {
        $token = $this->token($submittedVia, true);
        $listLink = 'href="'.route('tokens.index').'">';

        $response = $this->actingAs($this->user('super-admin'))->get(route('tokens.edit', $token));

        $response->assertSeeInOrder([$listLink, 'Back', 'Edit Token Submission', $listLink.'Cancel</a>'], false)
            ->assertDontSee('href="'.route('tokens.show', $token).'"', false)
            ->assertDontSee('href="'.route('tokens.show', $token).'#', false)
            ->assertDontSee('href="'.route('tokens.show', $token).'?', false);
    }

    #[TestWith(['portal', true])]
    #[TestWith(['staff', false])]
    public function test_a_resubmitted_token_is_reviewed_and_received_again(string $submittedVia, bool $staysWithSender): void
    {
        $token = $this->token($submittedVia, true);
        $administrator = $this->user('administrator');
        $token->update(['received_by' => $administrator->name, 'current_holder_id' => $administrator->id]);
        $agencyUser = $this->user('agency', ['agency_id' => $token->agency_id]);
        $this->actingAs($administrator)->post(route('tokens.feedback.store', $token), ['message' => 'Update the letter', 'return_token' => true])->assertSessionHasNoErrors();
        $this->get(route('tokens.edit', $token))->assertOk();

        $this->actingAs($agencyUser)->post(route('portal.tokens.resubmit', $token))->assertSessionHasNoErrors();

        $resubmitted = $token->fresh();
        $this->assertNull($resubmitted->received_at);
        $this->assertNull($resubmitted->received_by);
        $this->assertSame($staysWithSender ? $administrator->id : null, $resubmitted->current_holder_id);
        $this->actingAs($administrator)->get(route('tokens.edit', $token))->assertRedirect(route('tokens.show', $token));
        $this->get(route('tokens.show', $token))->assertSeeText('Receive submission');

        $this->post(route('tokens.receive', $token))->assertRedirect(route('tokens.edit', $token));

        $this->assertNotNull($token->fresh()->received_at);
        $this->assertSame($administrator->id, $token->fresh()->current_holder_id);
        $this->get(route('tokens.show', $token))->assertRedirect(route('tokens.edit', $token));
    }

    #[DataProvider('tokens')]
    public function test_agency_portal_pages_do_not_depend_on_receipt(string $submittedVia, bool $received): void
    {
        $token = $this->token($submittedVia, $received);
        TokenFeedback::create(['token_id' => $token->id, 'round' => 1, 'message' => 'Update the letter', 'created_by' => $token->created_by]);
        $this->actingAs($this->user('agency', ['agency_id' => $token->agency_id]));

        $list = $this->get(route('portal.tokens.index'));
        $details = $this->get(route('portal.tokens.show', $token));
        $edit = $this->get(route('portal.tokens.edit', $token));

        $list->assertSee('href="'.route('portal.tokens.show', $token).'"', false);
        $details->assertOk()->assertSee('href="'.route('portal.tokens.edit', $token).'"', false);
        $this->assertStringNotContainsString('no-store', (string) $details->headers->get('Cache-Control'));
        $edit->assertOk();
    }

    /** @return array<string, array{string, string, bool}> */
    private static function forRoles(string ...$roles): array
    {
        $cases = [];
        foreach ($roles as $role) {
            foreach (self::tokens() as $name => [$submittedVia, $received]) {
                $cases[$role.': '.$name] = [$role, $submittedVia, $received];
            }
        }

        return $cases;
    }

    /** A portal submission, or a staff token that is untouched (counts as received) or resubmitted by its agency. */
    private function token(string $submittedVia, bool $received): Token
    {
        $creator = User::factory()->create();
        $token = Token::create([
            'token_number' => 'DLS-'.fake()->unique()->numerify('########'), 'token_category_id' => $this->category()->id,
            'company_id' => $this->company()->id, 'agency_id' => $this->agency()->id, 'received_on' => '2026-12-01',
            'demanded_workers' => 10, 'created_by' => $creator->id, 'file_status' => 'pending', 'boesl_status' => 'pending',
            'submitted_via' => $submittedVia, 'received_at' => $submittedVia === 'portal' && $received ? '2026-12-01 09:00:00' : null,
        ]);
        if ($submittedVia === 'staff' && ! $received) {
            $token->activities()->create(['event' => TokenActivityEvent::Resubmitted, 'actor_id' => $creator->id]);
        }

        return $token;
    }

    private function category(): TokenCategory
    {
        return TokenCategory::firstOrCreate(['code' => 'DLS'], ['name' => 'Demand Letter Submission', 'is_active' => true]);
    }

    private function company(): Company
    {
        return Company::firstOrCreate(['name' => 'Harbour Company'], ['is_active' => true]);
    }

    private function agency(): Agency
    {
        return Agency::firstOrCreate(['name' => 'Dhaka Agency'], ['is_active' => true]);
    }

    /** @param array<string, mixed> $attributes */
    private function user(string $role, array $attributes = []): User
    {
        return User::factory()->create($attributes + ['role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true]);
    }

    /** @return array<string, mixed> */
    private function editPayload(Token $token): array
    {
        return [
            'company_id' => $token->company_id, 'agency_id' => $token->agency_id, 'token_category_id' => $token->token_category_id,
            'received_on' => '2026-12-02', 'demanded_workers' => 10, 'boesl_status' => 'sent', 'file_status' => 'approved', 'remarks' => 'Edited',
        ];
    }

    /** @return array<string, mixed> */
    private function reviewPayload(string $decision): array
    {
        return ['decision' => $decision, 'decision_note' => 'Checked', 'payment_status' => 'verified', 'receipt_number' => 'RCPT-1'];
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 20, 'application/pdf');
    }

    /**
     * Saves the values as another request would, after this one has read the token but before it locks the row.
     *
     * @param  array<string, mixed>  $values
     */
    private function changeAfterTheStageCheck(Token $token, array $values): void
    {
        $changed = false;
        Token::retrieved(function () use ($token, $values, &$changed): void {
            if (! $changed) {
                $changed = true;
                DB::table('tokens')->where('id', $token->id)->update($values);
            }
        });
    }

    /** @param array<string, mixed> $expected */
    private function assertNothingSaved(Token $token, array $expected): void
    {
        $this->assertEquals($expected, $token->fresh()->getAttributes());
        $this->assertSame(0, $token->activities()->where('event', '!=', TokenActivityEvent::Resubmitted)->count());
        $this->assertDatabaseEmpty('token_feedback');
        $this->assertDatabaseEmpty('token_status_histories');
        $this->assertDatabaseEmpty('token_transfer_histories');
        $this->assertDatabaseEmpty('audit_logs');
    }
}
