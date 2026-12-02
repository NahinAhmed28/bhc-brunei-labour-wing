<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Document;
use App\Models\Role;
use App\Models\Token;
use App\Models\TokenActivity;
use App\Models\TokenCategory;
use App\Models\TokenFeedback;
use App\Models\TokenStatusHistory;
use App\Models\TokenTransferHistory;
use App\Models\User;
use App\Services\TokenTimelineService;
use App\TokenActivityEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TokenJourneyTest extends TestCase
{
    use RefreshDatabase;

    public function test_submission_receipt_updates_documents_resubmission_resolution_and_acceptance_keep_one_complete_journey(): void
    {
        Storage::fake('local');
        [$portal, $admin, $company, $agency, $category] = $this->dependencies();
        $this->freezeTime();

        $this->actingAs($portal)->post(route('portal.tokens.store'), $this->portalPayload($company, $category))->assertRedirect();
        $token = Token::sole();
        $submitted = $token->activities()->sole();
        $this->assertSame(TokenActivityEvent::Submitted, $submitted->event);
        $this->assertSame($portal->id, $submitted->actor_id);
        $this->assertSame($agency->id, $submitted->actor_agency_id);
        $this->assertContains(['field' => 'demanded_workers', 'label' => 'Demanded workers', 'old' => null, 'new' => 10], $submitted->changes['fields']);
        $this->assertContains(['field' => 'pre_selected', 'label' => 'Pre selected', 'old' => null, 'new' => false], $submitted->changes['fields']);

        $this->travel(1)->seconds();
        $this->actingAs($admin)->post(route('tokens.receive', $token), ['note' => 'Received for review'])->assertRedirect();
        $received = $token->activities()->where('event', TokenActivityEvent::Received)->sole();
        $this->assertSame($portal->id, $received->from_user_id);
        $this->assertSame($admin->id, $received->to_user_id);
        $this->assertStringContainsString('Received from '.$agency->name, $received->note);
        $this->assertDatabaseHas('token_transfer_histories', ['token_id' => $token->id, 'new_holder_id' => $admin->id, 'remarks' => 'Received from '.$agency->name.': Received for review']);
        $this->assertNotNull($token->fresh()->received_at);

        $this->travel(1)->seconds();
        $this->post(route('tokens.feedback.store', $token), ['message' => 'Please correct the demand quantity and signature.', 'return_token' => true])->assertRedirect();
        $feedback = TokenFeedback::sole();
        $sentBack = $token->activities()->where('event', TokenActivityEvent::FeedbackSent)->sole();
        $this->assertSame($agency->id, $sentBack->to_agency_id);
        $this->assertNull($sentBack->to_company_id);
        $this->assertSame($feedback->id, $sentBack->token_feedback_id);
        $this->assertDatabaseHas('token_status_histories', ['token_id' => $token->id, 'new_value' => 'returned', 'note' => $feedback->message]);

        $this->travel(1)->seconds();
        $this->actingAs($portal)->put(route('portal.tokens.update', $token), $this->portalPayload($company, $category, 15))->assertRedirect();
        $updated = $token->activities()->where('event', TokenActivityEvent::FieldsUpdated)->sole();
        $this->assertSame($portal->id, $updated->actor_id);
        $this->assertContains(['field' => 'demanded_workers', 'label' => 'Demanded workers', 'old' => 10, 'new' => 15], $updated->changes['fields']);

        $this->post(route('portal.tokens.documents.store', $token), ['type' => 'demand-letter', 'file' => UploadedFile::fake()->create('signed-demand.pdf', 10, 'application/pdf')])->assertRedirect();
        $first = Document::sole();
        $this->put(route('portal.tokens.documents.update', ['token' => $token, 'document' => $first]), ['type' => 'demand-letter', 'file' => UploadedFile::fake()->create('corrected-demand.pdf', 10, 'application/pdf')])->assertRedirect();
        $newVersion = Document::orderByDesc('id')->firstOrFail();
        $documentActivity = $token->activities()->where('event', TokenActivityEvent::DocumentUploaded)->latest('id')->firstOrFail();
        $this->assertSame([
            'type' => 'demand-letter', 'name' => 'corrected-demand.pdf', 'version' => 2,
            'replaced_version' => 1, 'document_id' => $newVersion->id, 'replaced_document_id' => $first->id,
        ], $documentActivity->changes['documents'][0]);
        $this->assertDatabaseCount('documents', 2);
        Storage::disk('local')->assertExists($first->path);
        Storage::disk('local')->assertExists($newVersion->path);

        $this->travel(1)->seconds();
        $this->post(route('portal.tokens.resubmit', $token), ['note' => 'Corrected quantity and signed letter attached.'])->assertRedirect();
        $resubmitted = $token->activities()->where('event', TokenActivityEvent::Resubmitted)->sole();
        $this->assertSame($portal->id, $resubmitted->actor_id);
        $this->assertSame($admin->id, $resubmitted->to_user_id);
        $this->assertSame($feedback->id, $resubmitted->token_feedback_id);
        $this->assertSame('Corrected quantity and signed letter attached.', $resubmitted->note);
        $this->assertDatabaseHas('token_transfer_histories', ['token_id' => $token->id, 'new_holder_id' => $admin->id, 'transferred_by' => $portal->id, 'remarks' => 'Resubmitted after feedback round 1']);
        $this->assertDatabaseHas('token_status_histories', ['token_id' => $token->id, 'new_value' => 'pending', 'changed_by' => $portal->id, 'note' => 'Resubmitted after feedback round 1: Corrected quantity and signed letter attached.']);
        $this->assertNull($token->fresh()->received_at);
        $this->assertNull($token->fresh()->received_by);

        $this->travel(1)->seconds();
        $this->actingAs($admin)->patch(route('tokens.feedback.resolve', ['token' => $token, 'feedback' => $feedback]))->assertRedirect();
        $this->assertDatabaseHas('token_feedback', ['id' => $feedback->id, 'resolved_by' => $admin->id]);
        $this->assertDatabaseHas('token_activities', ['token_id' => $token->id, 'event' => 'feedback-resolved', 'actor_id' => $admin->id, 'token_feedback_id' => $feedback->id]);
        $this->get(route('tokens.show', $token))->assertSeeText('Full Token History')->assertSeeText('Submitted by agency')->assertSeeText('Feedback round 1');

        $this->travel(1)->seconds();
        $this->post(route('tokens.receive', $token))->assertRedirect(route('tokens.edit', $token));
        $this->assertNotNull($token->fresh()->received_at);

        $this->travel(1)->seconds();
        $this->put(route('tokens.update', $token), $this->staffPayload($company, $agency, $category, 15, ['file_status' => 'approved']))->assertRedirect();
        $this->assertNotNull($token->fresh()->accepted_at);
        $this->assertDatabaseHas('token_status_histories', ['token_id' => $token->id, 'new_value' => 'approved', 'changed_by' => $admin->id]);
        $timeline = TokenTimelineService::forToken($token->fresh(), true);
        $this->assertSame(['Submitted', 'Received', 'Sent back for update', 'Demand information updated', 'Document uploaded or replaced', 'Document uploaded or replaced', 'Resubmitted', 'Feedback resolved', 'Received', 'Accepted by BHC (locked)'], $timeline->pluck('title')->all());
        $this->assertCount(3, TokenTransferHistory::all());
        $this->assertCount(3, TokenStatusHistory::all());
        $this->get(route('tokens.modal', $token))->assertSeeText('Full token history')->assertSeeText('corrected-demand.pdf');
        $this->get(route('tokens.edit', $token))->assertSeeText('Full Token History')->assertSeeText('Feedback round 1');
    }

    public function test_each_feedback_round_stays_separate_and_resubmission_cannot_be_replayed(): void
    {
        [$portal, $admin, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $this->freezeTime();

        foreach ([1, 2] as $round) {
            $this->actingAs($admin)->post(route('tokens.feedback.store', $token), ['message' => 'Correction for round '.$round, 'return_token' => true])->assertRedirect();
            $feedback = $token->feedback()->where('round', $round)->sole();
            $this->travel(1)->seconds();
            $this->actingAs($portal)->post(route('portal.tokens.resubmit', $token), ['note' => 'Response for round '.$round])->assertRedirect();
            $count = TokenActivity::count();
            $this->post(route('portal.tokens.resubmit', $token))->assertSessionHasErrors('feedback');
            $this->assertSame($count, TokenActivity::count());
            $this->actingAs($admin)->patch(route('tokens.feedback.resolve', ['token' => $token, 'feedback' => $feedback]))->assertRedirect();
            $this->travel(1)->seconds();
        }

        $events = TokenTimelineService::forToken($token->fresh(), true)->filter(fn (array $entry): bool => $entry['round'] !== null)->values();
        $this->assertSame([1, 1, 1, 2, 2, 2], $events->pluck('round')->all());
        $this->assertSame(['Sent back for update', 'Resubmitted', 'Feedback resolved', 'Sent back for update', 'Resubmitted', 'Feedback resolved'], $events->pluck('title')->all());
        $this->assertDatabaseCount('token_transfer_histories', 2);
    }

    #[TestWith(['portal'])]
    #[TestWith(['staff'])]
    public function test_resubmission_for_an_inactive_feedback_sender_goes_to_the_admin_receive_queue(string $submittedVia): void
    {
        [$portal, $admin, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $token->update(['submitted_via' => $submittedVia]);
        $this->actingAs($admin);
        if ($submittedVia === 'portal') {
            $this->post(route('tokens.receive', $token))->assertRedirect();
        } else {
            $token->update(['current_holder_id' => $admin->id]);
        }
        $this->post(route('tokens.feedback.store', $token), ['message' => 'Update letter', 'return_token' => true])->assertRedirect();
        $admin->update(['is_active' => false]);
        $otherAdmin = $this->user('administrator');

        $this->actingAs($portal)->post(route('portal.tokens.resubmit', $token))->assertRedirect();

        $this->assertNull($token->fresh()->current_holder_id);
        $this->assertNull($token->fresh()->received_at);
        $this->assertDatabaseHas('token_transfer_histories', ['token_id' => $token->id, 'previous_holder_id' => $admin->id, 'new_holder_id' => null, 'transferred_by' => $portal->id]);
        $otherToken = $this->token($portal, $company, $agency, $category);
        $otherToken->update(['received_at' => now()]);
        $page = $this->actingAs($otherAdmin)->get(route('tokens.index', ['to_receive' => 1]));
        $this->assertSame([$token->id], $page->viewData('tokens')->getCollection()->modelKeys());
        $page->assertSeeText('To receive');
        $this->post(route('tokens.receive', $token))->assertRedirect();
        $this->assertSame($otherAdmin->id, $token->fresh()->current_holder_id);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_feedback_is_hidden_from_nonadmin_staff_in_pages_modal_timeline_and_audit(bool $portalSubmission): void
    {
        [$portal, $admin, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $token->update(['submitted_via' => $portalSubmission ? 'portal' : 'staff']);
        $this->actingAs($admin)->post(route('tokens.feedback.store', $token), ['message' => 'Private feedback secret', 'return_token' => true])->assertRedirect();
        $this->actingAs($portal)->post(route('portal.tokens.resubmit', $token), ['note' => 'Private portal response'])->assertRedirect();

        foreach (['viewer', 'data-entry'] as $role) {
            $viewer = $this->user($role);
            $this->actingAs($viewer)->get(route('tokens.show', $token))->assertDontSeeText('Private feedback secret')->assertDontSeeText('Private portal response');
            $this->get(route('tokens.modal', $token))->assertDontSeeText('Private feedback secret')->assertDontSeeText('Private portal response');
            $this->assertStringNotContainsString('Private feedback secret', TokenTimelineService::forToken($token->fresh())->toJson());
            $legacyStatusHtml = view('tokens.partials.status-history', ['token' => $token->fresh()->load('statusHistories.changedBy', 'activities')])->render();
            $this->assertStringNotContainsString('Private feedback secret', $legacyStatusHtml);
            $this->assertStringNotContainsString('Private portal response', $legacyStatusHtml);
        }
        $this->actingAs($this->user('viewer'))->get(route('audit.index'))->assertDontSeeText('Private feedback secret')->assertDontSeeText('Private portal response');
    }

    public function test_portal_timeline_redacts_internal_transfers_remarks_and_staff_fields(): void
    {
        [$portal, $admin, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category, ['received_at' => now()]);
        $holder = $this->user('administrator');
        $this->actingAs($admin)->put(route('tokens.update', $token), $this->staffPayload($company, $agency, $category, 12, [
            'current_holder_id' => $holder->id, 'remarks' => 'Secret internal remarks', 'change_reason' => 'Secret internal transfer note', 'bhc_number' => 'INTERNAL-BHC-REF',
        ]))->assertRedirect();

        $activity = $token->activities()->where('event', TokenActivityEvent::FieldsUpdated)->sole();
        $this->assertContains(['field' => 'demanded_workers', 'label' => 'Demanded workers', 'old' => 10, 'new' => 12], $activity->changes['fields']);
        $this->assertContains(['field' => 'remarks', 'label' => 'Internal remarks', 'old' => null, 'new' => 'Secret internal remarks'], $activity->changes['fields']);
        $this->actingAs($portal);
        $timeline = TokenTimelineService::forToken($token->fresh(), true);
        $this->assertContains('Under review at the High Commission', $timeline->pluck('title')->all());
        $json = $timeline->toJson();
        $this->assertStringNotContainsString('Secret internal', $json);
        $this->assertStringNotContainsString('INTERNAL-BHC-REF', $json);
        $transfer = $timeline->firstWhere('title', 'Under review at the High Commission');
        $this->assertNull($transfer['actor']);
        $this->assertNull($transfer['from']);
        $this->assertNull($transfer['to']);
    }

    public function test_acceptance_remains_locked_after_staff_change_the_status_again(): void
    {
        [$portal, $admin, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category, ['received_at' => now()]);
        $this->actingAs($admin)->post(route('tokens.feedback.store', $token), ['message' => 'Update the demand letter'])->assertRedirect();
        $this->put(route('tokens.update', $token), $this->staffPayload($company, $agency, $category, 10, ['file_status' => 'approved']))->assertRedirect();
        $acceptedAt = $token->fresh()->accepted_at;

        $this->put(route('tokens.update', $token), $this->staffPayload($company, $agency, $category, 10, ['file_status' => 'pending']))->assertRedirect();

        $this->assertSame('pending', $token->fresh()->file_status);
        $this->assertTrue($acceptedAt->equalTo($token->fresh()->accepted_at));
        $this->assertFalse(Gate::forUser($portal)->allows('update', $token->fresh()));
        $this->assertTrue(Gate::forUser($admin)->allows('update', $token->fresh()));
    }

    public function test_feedback_and_timeline_escape_html_in_messages_and_resubmission_notes(): void
    {
        [$portal, $admin, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $message = '<script>alert("feedback")</script>';
        $note = '<img src=x onerror=alert("response")>';
        $this->actingAs($admin)->post(route('tokens.feedback.store', $token), ['message' => $message, 'return_token' => true])->assertRedirect();
        $this->actingAs($portal)->post(route('portal.tokens.resubmit', $token), ['note' => $note])->assertRedirect();

        $this->actingAs($admin)->get(route('tokens.show', $token))
            ->assertSee(e($message), false)->assertSee(e($note), false)
            ->assertDontSee($message, false)->assertDontSee($note, false);
        $this->get(route('tokens.modal', $token))->assertSee(e($message), false)->assertDontSee($message, false);
    }

    public function test_staff_change_of_a_legacy_approved_token_without_an_acceptance_timestamp_keeps_it_locked(): void
    {
        [$portal, $admin, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category, ['received_at' => now()]);
        $this->actingAs($admin)->post(route('tokens.feedback.store', $token), ['message' => 'Update the demand letter'])->assertRedirect();
        $token->update(['file_status' => 'approved', 'accepted_at' => null]);

        $this->put(route('tokens.update', $token), $this->staffPayload($company, $agency, $category, 10, ['file_status' => 'pending']))->assertRedirect();

        $this->assertSame('pending', $token->fresh()->file_status);
        $this->assertNotNull($token->fresh()->accepted_at);
        $this->assertFalse(Gate::forUser($portal)->allows('update', $token->fresh()));
    }

    public function test_receive_and_feedback_management_require_admin_and_matching_feedback_token(): void
    {
        [$portal, $admin, $company, $agency, $category] = $this->dependencies();
        $token = $this->token($portal, $company, $agency, $category);
        $other = $this->token($portal, $company, $agency, $category);
        $this->actingAs($admin)->post(route('tokens.feedback.store', $token), ['message' => 'Fix demand'])->assertRedirect();
        $feedback = TokenFeedback::sole();
        $this->patch(route('tokens.feedback.resolve', ['token' => $other, 'feedback' => $feedback]))->assertNotFound();
        $this->post(route('tokens.receive', $token))->assertRedirect();
        $this->post(route('tokens.receive', $token))->assertSessionHasErrors('token');

        foreach ([$portal, $this->user('data-entry'), $this->user('viewer')] as $user) {
            $this->actingAs($user)->post(route('tokens.receive', $other))->assertForbidden();
            $this->post(route('tokens.feedback.store', $other), ['message' => 'Forged'])->assertForbidden();
            $this->patch(route('tokens.feedback.resolve', ['token' => $token, 'feedback' => $feedback]))->assertForbidden();
        }
        $this->assertDatabaseCount('token_feedback', 1);
        $this->assertNull($feedback->fresh()->resolved_at);
    }

    /** @return array{User, User, Company, Agency, TokenCategory} */
    private function dependencies(): array
    {
        $company = Company::create(['name' => 'Harbour company', 'is_active' => true]);
        $agency = Agency::create(['name' => 'Dhaka agency', 'is_active' => true]);
        $category = TokenCategory::create(['name' => 'Demand Letter Submission', 'code' => 'DLS', 'is_active' => true]);
        $portal = $this->user('agency', ['agency_id' => $agency->id]);

        return [$portal, $this->user('super-admin'), $company, $agency, $category];
    }

    private function user(string $role, array $attributes = []): User
    {
        return User::factory()->create($attributes + ['role_id' => Role::firstOrCreate(['name' => $role], ['label' => $role])->id, 'is_active' => true]);
    }

    /** @param array<string, mixed> $attributes */
    private function token(User $creator, Company $company, Agency $agency, TokenCategory $category, array $attributes = []): Token
    {
        return Token::create($attributes + [
            'token_number' => Token::randomNumber($category), 'token_category_id' => $category->id,
            'company_id' => $company->id, 'agency_id' => $agency->id, 'created_by' => $creator->id,
            'received_on' => today(), 'demanded_workers' => 10, 'submitted_via' => 'portal', 'file_status' => 'pending', 'boesl_status' => 'pending',
        ]);
    }

    private function portalPayload(Company $company, TokenCategory $category, int $workers = 10): array
    {
        return ['company_id' => $company->id, 'token_category_id' => $category->id, 'demanded_workers' => $workers, 'recommended_workers' => 0];
    }

    private function staffPayload(Company $company, Agency $agency, TokenCategory $category, int $workers, array $overrides = []): array
    {
        return $overrides + ['company_id' => $company->id, 'agency_id' => $agency->id, 'token_category_id' => $category->id,
            'received_on' => today()->toDateString(), 'demanded_workers' => $workers, 'boesl_status' => 'pending', 'file_status' => 'pending'];
    }
}
