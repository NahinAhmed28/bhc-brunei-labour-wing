<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Token;
use App\Models\TokenActivity;
use App\Models\TokenFeedback;
use App\Models\TokenStatusHistory;
use App\Models\TokenTransferHistory;
use App\Models\User;
use App\TokenActivityEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TokenJourneyService
{
    public const DEMAND_FIELDS = [
        'token_category_id' => 'Token category',
        'company_id' => 'Company',
        'agency_id' => 'Agency',
        'demanded_workers' => 'Demanded workers',
        'required_visa_attestation' => 'Required visa attestations',
        'required_worker_changes' => 'Workers requiring change',
        'pre_selected' => 'Pre selected',
        'recommended_workers' => 'Recommended workers',
        'portal_notes' => 'Note / Description',
    ];

    private const STAFF_FIELDS = [
        'token_number' => 'Token number', 'received_on' => 'Received on',
        'approved_workers' => 'Approved workers', 'bhc_number' => 'BHC number',
        'boesl_date' => 'BOESL date', 'site_visit_required' => 'Site visit required',
        'site_visit_date' => 'Site visit date', 'site_visit_by' => 'Site visit by',
        'visa_status' => 'Visa status', 'remarks' => 'Internal remarks',
        'amount' => 'Amount', 'receipt_number' => 'Receipt number',
    ];

    /** @param array<string, mixed> $attributes */
    public static function record(Token $token, TokenActivityEvent $event, User $actor, array $attributes = []): TokenActivity
    {
        return $token->activities()->create([
            'event' => $event,
            'actor_id' => $actor->id,
            'actor_agency_id' => $actor->isAgency() ? $actor->agency_id : null,
        ] + $attributes);
    }

    public static function recordSubmitted(Token $token, User $actor): TokenActivity
    {
        return self::record($token, TokenActivityEvent::Submitted, $actor, [
            'note' => 'Submitted through the portal.',
            'changes' => ['fields' => self::fieldChanges($token, [], self::DEMAND_FIELDS)],
        ]);
    }

    /**
     * Sends a portal draft to the High Commission: it gets its final category-coded number and today's
     * received date, and a review row for every applicable required document. The caller checks first
     * that nothing required is missing (TokenChecklistService::missingForSubmission()).
     *
     * @param  array<string, mixed>  $submitted  The demand information, for the audit trail.
     */
    public static function submit(Token $token, User $actor, array $submitted): void
    {
        $token->update([
            'is_draft' => false,
            'token_number' => Token::randomNumber($token->category),
            'submitted_at' => now(),
            'received_on' => today(),
            'updated_by' => $actor->id,
        ]);
        TokenChecklistService::syncItems($token);
        self::recordSubmitted($token, $actor);
        AuditService::record('portal-submit', 'tokens', $token, [], $submitted);
    }

    /**
     * One activity for the checklist files a returned token gained, replaced or removed. $note is the
     * portal user's Note / Description saved with the change.
     *
     * @param  list<array<string, mixed>>  $changes  From TokenChecklistService::saveDocuments().
     */
    public static function recordChecklistDocuments(Token $token, array $changes, User $actor, ?string $note = null): ?TokenActivity
    {
        if ($changes === []) {
            return null;
        }

        return self::record($token, TokenActivityEvent::DocumentUploaded, $actor, [
            'note' => $note, 'changes' => ['documents' => $changes],
        ]);
    }

    /** Approval needs every applicable required document verified or marked not applicable. */
    public static function approve(Token $token, User $actor, ?string $note = null): void
    {
        abort_unless($actor->isAdmin(), 403);
        DB::transaction(function () use ($token, $actor, $note): void {
            $token = Token::query()->lockForUpdate()->findOrFail($token->id);
            self::ensureUndecided($token);
            $unsettled = TokenChecklistService::unsettledForApproval($token);
            if ($unsettled !== []) {
                throw ValidationException::withMessages(['decision' => 'Verify each required document, or mark it not applicable, before approving: '.implode(', ', $unsettled).'.']);
            }

            self::decide($token, $actor, 'approved', TokenActivityEvent::Approved, $note);
            AuditService::record('approve-token', 'tokens', $token, [], ['file_status' => 'approved']);
        });
    }

    public static function reject(Token $token, User $actor, string $reason): void
    {
        abort_unless($actor->isAdmin(), 403);
        DB::transaction(function () use ($token, $actor, $reason): void {
            $token = Token::query()->lockForUpdate()->findOrFail($token->id);
            self::ensureUndecided($token);
            self::decide($token, $actor, 'rejected', TokenActivityEvent::Rejected, $reason);
            AuditService::record('reject-token', 'tokens', $token, [], ['file_status' => 'rejected']);
        });
    }

    /** @param array<string, mixed> $old */
    public static function recordFieldChanges(Token $token, array $old, User $actor, ?string $note = null): ?TokenActivity
    {
        if (! $token->isPortalSubmission() && ! $actor->isPortalUser()) {
            return null;
        }

        $fields = self::fieldChanges($token, $old, self::DEMAND_FIELDS + ($actor->isPortalUser() ? [] : self::STAFF_FIELDS));
        if ($fields === []) {
            return null;
        }

        return self::record($token, TokenActivityEvent::FieldsUpdated, $actor, [
            'note' => $note, 'changes' => ['fields' => $fields],
        ]);
    }

    /** $note is the portal user's Note / Description saved with this version. */
    public static function recordDocument(Token $token, Document $document, User $actor, ?Document $replaced = null, ?string $note = null): TokenActivity
    {
        return self::record($token, TokenActivityEvent::DocumentUploaded, $actor, [
            'note' => $note,
            'changes' => ['documents' => [[
                'type' => $document->type, 'name' => $document->original_name,
                'version' => (int) $document->version, 'replaced_version' => $replaced === null ? null : (int) $replaced->version,
                'document_id' => $document->id, 'replaced_document_id' => $replaced?->id,
            ]]],
        ]);
    }

    public static function receive(Token $token, User $actor, ?string $note = null): void
    {
        abort_unless($actor->isAdmin(), 403);
        DB::transaction(function () use ($token, $actor, $note): void {
            $token = Token::query()->lockForUpdate()->findOrFail($token->id);
            if (! $token->isAwaitingReceipt()) {
                throw ValidationException::withMessages(['token' => 'This token is not waiting to be received.']);
            }

            $token->load(['creator.agency', 'creator.company']);
            $submission = $token->activities()->whereIn('event', [TokenActivityEvent::Submitted, TokenActivityEvent::Resubmitted])
                ->with('actorAgency', 'actorCompany')->latest('id')->first();
            $source = $submission?->actorAgency?->name ?? $submission?->actorCompany?->name
                ?? $token->creator?->agency?->name ?? $token->creator?->company?->name ?? 'portal';
            $transfer = self::transfer($token, $actor->id, $actor, 'Received from '.$source.($note ? ': '.$note : ''));
            $token->update(['received_at' => now(), 'received_by' => $actor->name, 'updated_by' => $actor->id]);
            self::record($token, TokenActivityEvent::Received, $actor, [
                'from_user_id' => $submission?->actor_id ?? $token->created_by, 'to_user_id' => $actor->id,
                'note' => 'Received from '.$source.($note ? ': '.$note : ''),
                'changes' => ['transfer_history_id' => $transfer->id],
            ]);
            AuditService::record('receive-portal-token', 'tokens', $token);
        });
    }

    public static function addFeedback(Token $token, User $actor, string $message, bool $returnToken = false): TokenFeedback
    {
        abort_unless($actor->isAdmin(), 403);

        return DB::transaction(function () use ($token, $actor, $message, $returnToken): TokenFeedback {
            $token = Token::query()->lockForUpdate()->findOrFail($token->id);
            $feedback = $token->feedback()->create([
                'round' => ($token->feedback()->max('round') ?? 0) + 1,
                'message' => $message, 'created_by' => $actor->id,
            ]);
            $old = $token->toArray();
            if ($returnToken && $token->file_status !== 'cancelled') {
                $token->update(['file_status' => 'returned', 'updated_by' => $actor->id]);
                self::recordStatusChanges($token, $old, $actor->id, $message);
            }
            self::record($token, TokenActivityEvent::FeedbackSent, $actor, [
                'from_user_id' => $actor->id,
                'to_agency_id' => $token->agency_id,
                'token_feedback_id' => $feedback->id, 'note' => $message,
                'changes' => ['round' => $feedback->round, 'status' => $token->file_status,
                    'status_history_id' => $returnToken && ($old['file_status'] ?? null) !== $token->file_status ? $token->statusHistories()->value('id') : null],
            ]);
            AuditService::record('add-feedback', 'tokens', $feedback, [], ['token_id' => $token->id, 'round' => $feedback->round]);

            return $feedback;
        });
    }

    /**
     * A resubmitted token must be received again, because administrators review it only before receipt. A
     * portal submission stays with the administrator who sent the feedback; any other token joins the receive queue.
     */
    public static function resubmit(Token $token, User $actor, ?string $note = null): void
    {
        DB::transaction(function () use ($token, $actor, $note): void {
            $token = Token::query()->lockForUpdate()->findOrFail($token->id);
            abort_unless($actor->isPortalUser() && $actor->can('resubmit', $token), 403);
            $feedback = $token->openFeedback()->whereNull('resubmitted_at')->with('creator')->get();
            if ($feedback->isEmpty()) {
                throw ValidationException::withMessages(['feedback' => 'There is no feedback waiting for resubmission.']);
            }
            $missing = TokenChecklistService::missingForSubmission($token);
            if ($missing !== []) {
                throw ValidationException::withMessages($missing);
            }

            $latest = $feedback->last();
            $sender = $latest->creator;
            $holderId = $token->isPortalSubmission() && $sender?->is_active && ! $sender->isPortalUser() ? $sender->id : null;
            $transfer = self::transfer($token, $holderId, $actor, 'Resubmitted after feedback round '.$latest->round);
            $token->update(['received_at' => null, 'received_by' => null]);
            $old = $token->toArray();
            $token->update(['file_status' => 'pending', 'updated_by' => $actor->id]);
            $statusNote = 'Resubmitted after feedback '.implode(', ', $feedback->map(fn (TokenFeedback $item): string => 'round '.$item->round)->all()).($note ? ': '.$note : '');
            if (($old['file_status'] ?? null) === 'pending') {
                TokenStatusHistory::create(['token_id' => $token->id, 'field' => 'file_status', 'previous_value' => 'pending', 'new_value' => 'pending', 'changed_by' => $actor->id, 'note' => $statusNote]);
            } else {
                self::recordStatusChanges($token, $old, $actor->id, $statusNote);
            }
            $statusHistoryId = $token->statusHistories()->latest('id')->value('id');
            foreach ($feedback as $item) {
                $item->update(['resubmitted_at' => now()]);
                self::record($token, TokenActivityEvent::Resubmitted, $actor, [
                    'from_user_id' => $actor->id, 'to_user_id' => $holderId, 'token_feedback_id' => $item->id, 'note' => $note,
                    'changes' => ['round' => $item->round, 'transfer_history_id' => $transfer->id, 'status_history_id' => $statusHistoryId],
                ]);
            }
            AuditService::record('resubmit-token', 'tokens', $token, [], ['feedback_ids' => $feedback->modelKeys(), 'holder_id' => $holderId]);
        });
    }

    public static function resolveFeedback(TokenFeedback $feedback, User $actor): void
    {
        abort_unless($actor->isAdmin(), 403);
        DB::transaction(function () use ($feedback, $actor): void {
            Token::query()->whereKey($feedback->token_id)->lockForUpdate()->firstOrFail();
            $feedback = TokenFeedback::query()->lockForUpdate()->findOrFail($feedback->id);
            if ($feedback->resolved_at !== null) {
                throw ValidationException::withMessages(['feedback' => 'This feedback is already resolved.']);
            }
            $feedback->update(['resolved_at' => now(), 'resolved_by' => $actor->id]);
            self::record($feedback->token, TokenActivityEvent::FeedbackResolved, $actor, [
                'token_feedback_id' => $feedback->id, 'note' => 'Feedback round '.$feedback->round.' resolved.',
                'changes' => ['round' => $feedback->round],
            ]);
            AuditService::record('resolve-feedback', 'tokens', $feedback);
        });
    }

    /** @param array<string, mixed> $old */
    public static function recordStatusChanges(Token $token, array $old, int $userId, ?string $note): void
    {
        foreach (['boesl_status', 'file_status'] as $field) {
            if (($old[$field] ?? null) !== $token->$field) {
                TokenStatusHistory::create([
                    'token_id' => $token->id, 'field' => $field, 'previous_value' => $old[$field] ?? null,
                    'new_value' => $token->$field, 'note' => $field === 'file_status' ? $note : null, 'changed_by' => $userId,
                ]);
            }
        }
        if (($token->file_status === 'approved' || ($old['file_status'] ?? null) === 'approved') && $token->accepted_at === null) {
            $token->update(['accepted_at' => ($old['file_status'] ?? null) === 'approved' ? ($old['updated_at'] ?? now()) : now()]);
        }
    }

    private static function ensureUndecided(Token $token): void
    {
        if ($token->isPortalLocked()) {
            throw ValidationException::withMessages(['decision' => 'This token already has a final decision.']);
        }
    }

    /** Sets the final token status with its note, recorded once in the status history and once for the portal. */
    private static function decide(Token $token, User $actor, string $status, TokenActivityEvent $event, ?string $note): void
    {
        $old = $token->toArray();
        $token->update(['file_status' => $status, 'updated_by' => $actor->id]);
        self::recordStatusChanges($token, $old, $actor->id, $note);
        self::record($token, $event, $actor, [
            'note' => $note,
            'changes' => ['status' => $status, 'status_history_id' => $token->statusHistories()->value('id')],
        ]);
    }

    private static function transfer(Token $token, ?int $holderId, User $actor, string $remarks): TokenTransferHistory
    {
        $history = TokenTransferHistory::create([
            'token_id' => $token->id, 'previous_holder_id' => $token->current_holder_id,
            'new_holder_id' => $holderId, 'transferred_by' => $actor->id, 'transferred_at' => now(), 'remarks' => $remarks,
        ]);
        $token->update(['current_holder_id' => $holderId]);

        return $history;
    }

    /** @param array<string, mixed> $old
     * @param  array<string, string>  $labels
     * @return list<array{field: string, label: string, old: mixed, new: mixed}>
     */
    private static function fieldChanges(Token $token, array $old, array $labels): array
    {
        $changes = [];
        foreach ($labels as $field => $label) {
            $previous = $old[$field] ?? null;
            $current = $token->toArray()[$field] ?? null;
            $changed = ! array_key_exists($field, $old)
                ? $current !== null
                : (is_bool($current) ? $previous !== $current : (string) $previous !== (string) $current);
            if ($changed) {
                $changes[] = ['field' => $field, 'label' => $label, 'old' => $previous, 'new' => $current];
            }
        }

        return $changes;
    }
}
