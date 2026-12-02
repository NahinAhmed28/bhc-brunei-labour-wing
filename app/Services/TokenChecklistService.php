<?php

namespace App\Services;

use App\DocumentReviewStatus;
use App\Models\Document;
use App\Models\DocumentCheckpoint;
use App\Models\DocumentRequirement;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\TokenChecklistCheckpoint;
use App\Models\TokenChecklistItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The required-document checklist of a token: which documents apply, what the agency uploaded,
 * linked or explained, what is still missing, and the High Commission's review of each document.
 *
 * A checklist row is a requirement and a slot. Slot 0 is a normal section; a per-recommended-worker
 * section has one row per recommended worker (slots 1..Token::MAX_RECOMMENDED_WORKERS). Every form
 * input and error key uses the row key from rowKey(): the requirement id for slot 0, "{id}-{slot}" otherwise.
 */
class TokenChecklistService
{
    /** Form and error key of a checklist row: "12" for a normal section, "12-1" for recommended worker 1. */
    public static function rowKey(DocumentRequirement $requirement, int $slot): string
    {
        return self::itemKey($requirement->id, $slot);
    }

    /**
     * The slots a requirement has rows for: [0], or one per possible recommended worker.
     *
     * @return list<int>
     */
    public static function slotsFor(DocumentRequirement $requirement): array
    {
        return $requirement->per_recommended_worker ? range(1, Token::MAX_RECOMMENDED_WORKERS) : [0];
    }

    /** The section name, or "Recommended Worker 2" for a recommended worker's copy of a per-worker section. */
    public static function rowLabel(DocumentRequirement $requirement, int $slot): string
    {
        return $slot === 0 ? $requirement->name : 'Recommended Worker '.$slot;
    }

    /**
     * Whether the category's checklist has an active section holding the demand letter, in which case the
     * portal's separate demand letter upload is not offered.
     */
    public static function checklistHoldsDemandLetter(?TokenCategory $category): bool
    {
        return (bool) $category?->documentRequirements->contains(fn (DocumentRequirement $requirement): bool => $requirement->is_active && $requirement->provides_demand_letter);
    }

    /**
     * Whether the section must be provided before submission and verified (or marked not applicable)
     * before approval. The section that holds the demand letter always is, whatever its switch says.
     */
    public static function isRequired(DocumentRequirement $requirement): bool
    {
        return $requirement->is_required || $requirement->provides_demand_letter;
    }

    /**
     * Whether the agency may explain why the section's document is not available instead of providing it.
     * The demand letter is mandatory, so the section that holds it never accepts an explanation.
     */
    public static function acceptsException(DocumentRequirement $requirement): bool
    {
        return $requirement->allows_exception && ! $requirement->provides_demand_letter;
    }

    /**
     * Whether the row belongs to the token: an active requirement within its worker threshold, and for a
     * per-worker row, a recommended worker the token has.
     */
    public static function slotApplies(Token $token, DocumentRequirement $requirement, int $slot): bool
    {
        return $requirement->is_active && $requirement->appliesTo($token->workerQuantity())
            && ($slot === 0 || $slot <= $token->recommendedWorkerCount());
    }

    /**
     * Rows for the token's category in checklist order. Rows that no longer apply (fewer workers, fewer
     * recommended workers, or a deactivated requirement) stay listed only when something was provided for them.
     * checkpoints lists the section's checklist lines with their review on this row (status is pending
     * until reviewed); it is empty for a section reviewed as a whole.
     *
     * @return Collection<int, array{key: string, requirement: DocumentRequirement, slot: int, label: string, item: ?TokenChecklistItem, applies: bool, open: bool, checkpoints: Collection<int, array{checkpoint: DocumentCheckpoint, review: ?TokenChecklistCheckpoint, status: DocumentReviewStatus}>}>
     */
    public static function rows(Token $token): Collection
    {
        $token->loadMissing([
            'category.documentRequirements.checkpoints',
            'checklistItems.documents.uploader', 'checklistItems.supersededDocuments',
            'checklistItems.attestedDocument.token', 'checklistItems.reviewer', 'checklistItems.originalVerifier',
            'checklistItems.checkpointReviews.reviewer',
        ]);
        $items = self::keyItems($token->checklistItems);
        $isSentBack = ! $token->is_draft && $token->isSentBackForUpdate();
        $rows = [];

        foreach ($token->category?->documentRequirements ?? new EloquentCollection as $requirement) {
            foreach (self::slotsFor($requirement) as $slot) {
                $key = self::rowKey($requirement, $slot);
                $item = $items->get($key)?->setRelation('requirement', $requirement);
                $applies = self::slotApplies($token, $requirement, $slot);
                if (! $applies && ! $item?->isProvided()) {
                    continue;
                }

                $rows[] = [
                    'key' => $key,
                    'requirement' => $requirement,
                    'slot' => $slot,
                    'label' => self::rowLabel($requirement, $slot),
                    'item' => $item,
                    'applies' => $applies,
                    'open' => $token->is_draft || ($isSentBack && self::isOpenForCorrection($item, $applies)),
                    'checkpoints' => $requirement->checkpoints->map(fn (DocumentCheckpoint $checkpoint): array => [
                        'checkpoint' => $checkpoint,
                        'review' => $item?->checkpointReviews->firstWhere('document_checkpoint_id', $checkpoint->id),
                        'status' => $item?->checkpointStatus($checkpoint->id) ?? DocumentReviewStatus::Pending,
                    ])->values(),
                ];
            }
        }

        return collect($rows);
    }

    /**
     * On a returned token, only applicable documents marked missing or invalid, or not provided yet, may
     * change. An explanation the High Commission accepted (marked not applicable or verified) stays closed.
     */
    public static function isOpenForCorrection(?TokenChecklistItem $item, bool $applies): bool
    {
        if (! $applies) {
            return false;
        }

        return $item === null || $item->reviewStatus()->needsCorrection()
            || (! $item->isProvided() && ! ($item->hasException() && $item->reviewStatus()->isSettled()));
    }

    /**
     * Demand letters the High Commission accepted on Demand Letter Submission tokens the user can see,
     * newest first, each with its token loaded. $companyId keeps only letters for that company. A token's
     * letter is its latest demand-letter document, otherwise the first current file of its checklist
     * section that holds the demand letter (provides_demand_letter).
     *
     * @return Collection<int, Document>
     */
    public static function attestedDemandLetters(User $user, ?int $companyId = null): Collection
    {
        return Token::query()->visibleToPortal($user)
            ->when($companyId !== null, fn (Builder $query): Builder => $query->where('company_id', $companyId))
            ->whereHas('category', fn (Builder $category): Builder => $category->whereRaw('UPPER(code) = ?', ['DLS']))
            ->where(fn (Builder $accepted): Builder => $accepted->whereNotNull('accepted_at')->orWhere('file_status', 'approved'))
            ->whereNull('cancelled_at')->where('file_status', '!=', 'cancelled')
            ->with([
                'company',
                'documents' => fn ($documents) => $documents->whereNull('worker_id')->where('type', 'demand-letter')->orderByDesc('version')->orderByDesc('id'),
                'checklistItems' => fn ($items) => $items->where('recommended_worker', 0)
                    ->whereHas('requirement', fn (Builder $requirement): Builder => $requirement->where('provides_demand_letter', true))
                    ->with('documents')->orderBy('id'),
            ])
            ->latest('id')
            ->get()
            ->map(fn (Token $token): ?Document => ($token->documents->first()
                ?? $token->checklistItems->flatMap(fn (TokenChecklistItem $item): Collection => $item->documents)->first())
                ?->setRelation('token', $token))
            ->filter()
            ->values();
    }

    /**
     * Verified documents of the same requirement on the user's earlier tokens for that company (or any of
     * those companies), which a new token may reuse instead of uploading them again: the files and linked
     * document of each verified section, newest first, without duplicates within a company, each with the
     * token it was verified on (and that token's company) as its token relation. One query serves every
     * company. Drafts, rejected and cancelled tokens, and $except (the token being edited) are left out.
     *
     * @param  int|list<int>|null  $companyIds
     * @return Collection<int, Document>
     */
    public static function reusableDocuments(User $user, DocumentRequirement $requirement, int|array|null $companyIds, ?Token $except = null): Collection
    {
        $companyIds = array_values(array_unique(array_map('intval', array_filter((array) $companyIds, fn (mixed $id): bool => $id !== null))));
        if ($companyIds === [] || ! $requirement->reusable_for_company) {
            return collect();
        }

        return self::reusableItemsQuery($requirement, $companyIds, $except)
            ->whereHas('token', fn (Builder $tokens): Builder => $tokens->visibleToPortal($user))
            ->with(['token.company', 'documents', 'attestedDocument'])
            ->get()
            ->flatMap(fn (TokenChecklistItem $item): Collection => $item->documents->push($item->attestedDocument)
                ->filter(fn (?Document $document): bool => $document !== null && $document->superseded_at === null)
                ->map(fn (Document $document): Document => (clone $document)->setRelation('token', $item->token)))
            ->sortByDesc('id')
            ->unique(fn (Document $document): string => $document->token->company_id.'-'.$document->id)
            ->values();
    }

    /**
     * Verified, active company sections may be reused across categories sharing that section's name.
     *
     * @param  list<int>  $companyIds
     */
    private static function reusableItemsQuery(DocumentRequirement $requirement, array $companyIds, ?Token $except = null): Builder
    {
        return TokenChecklistItem::query()
            ->whereHas('requirement', fn (Builder $sections): Builder => $sections
                ->where('name', $requirement->name)->where('reusable_for_company', true)->where('is_active', true))
            ->where('status', DocumentReviewStatus::Verified->value)
            ->whereHas('token', fn (Builder $tokens): Builder => $tokens
                ->where('is_draft', false)->whereIn('company_id', $companyIds)
                ->whereHas('category', fn (Builder $categories): Builder => $categories->where('is_active', true))
                ->when($except?->exists, fn (Builder $query): Builder => $query->whereKeyNot($except->id))
                ->whereNull('cancelled_at')
                ->where(fn (Builder $status): Builder => $status->whereNull('file_status')->orWhereNotIn('file_status', ['rejected', 'cancelled'])));
    }

    /** A saved reuse choice must still have a current, verified source in the same agency and company. */
    private static function reusableLinkIsCurrent(Token $token, DocumentRequirement $requirement, int $documentId): bool
    {
        return self::reusableItemsQuery($requirement, [$token->company_id], $token)
            ->whereHas('token', fn (Builder $tokens): Builder => $tokens->where('agency_id', $token->agency_id))
            ->where(fn (Builder $items): Builder => $items
                ->whereHas('documents', fn (Builder $documents): Builder => $documents->whereKey($documentId))
                ->orWhereHas('attestedDocument', fn (Builder $documents): Builder => $documents->whereKey($documentId)->whereNull('superseded_at')))
            ->exists();
    }

    /**
     * Applies the checklist part of a portal form, row by row: removed files, the linked document choice
     * (attested demand letter or reused verified document), new uploads and the explanation of a document
     * that is not available. A single-file document is replaced by its new upload; a multi-file document
     * gains the new files. Replaced and removed files are superseded, never deleted. Drafts may change any
     * document, a returned token only the documents open for correction. Per-worker rows beyond the
     * token's recommended workers only accept removals.
     *
     * @param  list<string>  $storedPaths  Files stored by this call, for the caller to delete if its transaction fails.
     * @return list<array<string, mixed>> The changes, in the shape TokenJourneyService records for document activity.
     */
    public static function saveDocuments(Token $token, Request $request, User $actor, array &$storedPaths): array
    {
        $token->loadMissing('category.documentRequirements.checkpoints');
        $items = self::keyItems($token->checklistItems()->with(['documents', 'checkpointReviews'])->get());
        $recommended = $token->recommendedWorkerCount();
        $removeIds = array_map('intval', (array) $request->input('remove_documents', []));
        $changes = [];

        if ($token->is_draft) {
            self::discardOtherCategoryDocuments($token, $items);
        }

        foreach ($token->category->documentRequirements->where('is_active', true) as $requirement) {
            foreach (self::slotsFor($requirement) as $slot) {
                $key = self::rowKey($requirement, $slot);
                $label = self::rowLabel($requirement, $slot);
                $item = $items->get($key)?->setRelation('requirement', $requirement);
                $inSlot = $slot === 0 || $slot <= $recommended;

                $files = $inSlot ? self::uploadedFiles($request, $key) : [];
                $linkedId = $inSlot && $requirement->accepts_attested_demand_letter ? ($request->integer('attested_documents.'.$key) ?: null) : null;
                $isReuse = false;
                if ($linkedId === null && $inSlot && $requirement->reusable_for_company) {
                    $linkedId = $request->integer('reused_documents.'.$key) ?: null;
                    $isReuse = $linkedId !== null;
                }
                $clearsLinked = $item?->attested_document_id !== null && $linkedId === null
                    && ($files !== [] || $request->input('attested_source.'.$key) === 'upload');
                $changesLink = $linkedId !== null && $linkedId !== $item?->attested_document_id;
                $removals = $item?->documents->whereIn('id', $removeIds) ?? new EloquentCollection;

                $keepsFiles = $linkedId === null && ($item?->documents->whereNotIn('id', $removeIds)->isNotEmpty() ?? false);
                $providedAfter = $files !== [] || $linkedId !== null || $keepsFiles || ($item?->attested_document_id !== null && ! $clearsLinked);
                $reason = $item?->exception_reason;
                if ($providedAfter) {
                    $reason = null;
                } elseif ($inSlot && self::acceptsException($requirement) && $request->has('exception_reasons.'.$key)) {
                    $reason = trim((string) $request->input('exception_reasons.'.$key)) ?: null;
                }
                $changesReason = $reason !== $item?->exception_reason;

                if ($files === [] && $removals->isEmpty() && ! $clearsLinked && ! $changesLink && ! $changesReason) {
                    continue;
                }

                if (! $token->is_draft && ! self::isOpenForCorrection($item, self::slotApplies($token, $requirement, $slot))) {
                    throw ValidationException::withMessages(['documents.'.$key => $label.' is not open for correction.']);
                }

                $linked = $changesLink ? self::linkableDocument($token, $requirement, $key, $label, $linkedId, $isReuse, $actor) : null;

                $item ??= $token->checklistItems()->create([
                    'document_requirement_id' => $requirement->id,
                    'recommended_worker' => $slot,
                    'status' => DocumentReviewStatus::Pending,
                    'original_status' => $requirement->requires_original_verification ? DocumentReviewStatus::Pending : null,
                ])->setRelation('documents', new EloquentCollection)->setRelation('checkpointReviews', new EloquentCollection)->setRelation('requirement', $requirement);
                $auditContext = ['token_id' => $token->id, 'requirement_id' => $requirement->id] + ($slot > 0 ? ['recommended_worker' => $slot] : []);

                // Files that stop being current: the ones ticked for removal, every uploaded copy once a linked
                // document is chosen, and the current file of a single-file document that gets a new upload.
                $superseded = $removals;
                $replaced = null;
                if ($linkedId !== null) {
                    $files = [];
                    $superseded = $item->documents;
                    if ($linked !== null) {
                        $item->update(['attested_document_id' => $linked->id]);
                        $source = $linked->token?->token_number;
                        $changes[] = ['type' => Document::CHECKLIST_TYPE, 'label' => $label,
                            'name' => $isReuse ? 'Reused verified document from '.$source : 'Attested demand letter '.$source,
                            'version' => null, 'replaced_version' => null, 'document_id' => $linked->id, 'replaced_document_id' => null,
                            'token_id' => $linked->token_id, 'attested' => true, 'reused' => $isReuse];
                        AuditService::record($isReuse ? 'reuse-document' : 'choose-attested-letter', 'documents', $item, [], $auditContext + ['document_id' => $linked->id]
                            + ($isReuse ? ['current_use_confirmed' => $request->boolean('reuse_confirmed.'.$key)] : []));
                    }
                } elseif ($clearsLinked) {
                    $item->update(['attested_document_id' => null]);
                }
                if ($files !== [] && ! $requirement->allows_multiple_files) {
                    $replaced = $item->documents->first();
                    $superseded = $superseded->merge($item->documents);
                }

                foreach ($superseded->unique('id') as $document) {
                    $document->update(['superseded_at' => now()]);
                    if ($replaced !== null && $document->is($replaced)) {
                        continue;
                    }
                    $changes[] = ['type' => Document::CHECKLIST_TYPE, 'label' => $label, 'name' => $document->original_name, 'version' => (int) $document->version,
                        'replaced_version' => null, 'document_id' => $document->id, 'replaced_document_id' => null, 'removed' => true];
                    AuditService::record('remove-document', 'documents', $document, [], $auditContext + ['version' => (int) $document->version]);
                }

                $version = (int) Document::withTrashed()->where('token_checklist_item_id', $item->id)->max('version');
                foreach ($files as $file) {
                    $document = self::storeFile($token, $item, $file, ++$version, $actor, $key, $label, $storedPaths);
                    $changes[] = ['type' => Document::CHECKLIST_TYPE, 'label' => $label, 'name' => $document->original_name, 'version' => $version,
                        'replaced_version' => $replaced === null ? null : (int) $replaced->version, 'document_id' => $document->id, 'replaced_document_id' => $replaced?->id];
                    AuditService::record($replaced === null ? 'upload-document' : 'replace-document', 'documents', $document,
                        $replaced === null ? [] : ['document_id' => $replaced->id, 'version' => (int) $replaced->version],
                        $auditContext + ['version' => $version]);
                }

                if ($changesReason) {
                    $item->update(['exception_reason' => $reason]);
                    if ($reason !== null) {
                        // The explanation itself is shown with the document, not copied into the activity or the audit.
                        $changes[] = ['type' => Document::CHECKLIST_TYPE, 'label' => $label, 'name' => 'Explained why the document is not available',
                            'version' => null, 'replaced_version' => null, 'document_id' => null, 'replaced_document_id' => null, 'exception' => true];
                        AuditService::record('explain-missing-document', 'documents', $item, [], $auditContext);
                    }
                }

                if (! $token->is_draft) {
                    $item->reopenForReview();
                }
            }
        }

        return $changes;
    }

    /**
     * What still stops the token from being submitted or resubmitted, keyed for the form's error bag
     * (documents.{row key}): an applicable required document with nothing provided and no accepted kind of
     * explanation, or one the High Commission marked missing or invalid that has not been replaced since.
     *
     * @return array<string, string>
     */
    public static function missingForSubmission(Token $token): array
    {
        $token->loadMissing('category.documentRequirements.checkpoints');
        $items = self::keyItems($token->checklistItems()->with('documents')->get());
        $errors = [];

        foreach ($token->category->documentRequirements as $requirement) {
            foreach (self::slotsFor($requirement) as $slot) {
                if (! self::slotApplies($token, $requirement, $slot)) {
                    continue;
                }
                $key = self::rowKey($requirement, $slot);
                $label = self::rowLabel($requirement, $slot);
                $item = $items->get($key)?->setRelation('requirement', $requirement);
                if ($requirement->reusable_for_company && $item?->attested_document_id !== null
                    && ! self::reusableLinkIsCurrent($token, $requirement, $item->attested_document_id)) {
                    $errors['documents.'.$key] = 'The reused '.$label.' document is no longer current and verified. Upload a current copy or choose another verified document.';
                } elseif ($item?->reviewStatus()->needsCorrection()) {
                    $errors['documents.'.$key] = 'Replace the '.$label.' document marked '.strtolower($item->reviewStatus()->label()).' by the High Commission.';
                } elseif (self::isRequired($requirement) && ! $item?->isProvided() && ! (self::acceptsException($requirement) && $item?->hasException())) {
                    $errors['documents.'.$key] = match (true) {
                        self::acceptsException($requirement) => 'Upload the '.$label.' document or explain why it is not available.',
                        $requirement->accepts_attested_demand_letter => 'Choose an attested demand letter or upload a copy for '.$label.'.',
                        default => 'Upload the '.$label.' document.',
                    };
                }
            }
        }

        return $errors;
    }

    /** Creates the review row of every applicable document (and recommended worker's copy) that does not have one yet. */
    public static function syncItems(Token $token): void
    {
        $token->loadMissing('category.documentRequirements');
        $existing = $token->checklistItems()->get(['document_requirement_id', 'recommended_worker'])
            ->map(fn (TokenChecklistItem $item): string => self::itemKey($item->document_requirement_id, (int) $item->recommended_worker))
            ->all();

        foreach ($token->category->documentRequirements as $requirement) {
            foreach (self::slotsFor($requirement) as $slot) {
                if (! self::slotApplies($token, $requirement, $slot) || in_array(self::rowKey($requirement, $slot), $existing, true)) {
                    continue;
                }
                $token->checklistItems()->create([
                    'document_requirement_id' => $requirement->id,
                    'recommended_worker' => $slot,
                    'status' => DocumentReviewStatus::Pending,
                    'original_status' => $requirement->requires_original_verification ? DocumentReviewStatus::Pending : null,
                ]);
            }
        }
    }

    /**
     * Saves the High Commission's review: each document's online check and remark (for a section with
     * checkpoints, each checkpoint's check and remark, the section status following from them), each
     * original's check, and the payment check. Input is keyed by row key:
     * items[KEY][status|remark|original_status|original_remark|checks][CHECKPOINT_ID][status|remark].
     * Only checkpoints whose check or remark changes get a review row, reviewer and audit entry; a checkpoint
     * never checked that is posted as pending without a remark stays without one.
     * The audit keeps statuses only, because remarks are feedback for the agency.
     *
     * @param  array{items?: array<int|string, array<string, mixed>>, payment_status: string, payment_remark?: ?string, amount?: mixed, receipt_number?: ?string}  $review
     */
    public static function saveReview(Token $token, array $review, User $reviewer): void
    {
        $old = [];
        $new = [];

        foreach (self::rows($token) as ['key' => $key, 'requirement' => $requirement, 'slot' => $slot, 'item' => $item]) {
            $input = $review['items'][$key] ?? null;
            if (! is_array($input)) {
                continue;
            }
            $item ??= $token->checklistItems()->create([
                'document_requirement_id' => $requirement->id,
                'recommended_worker' => $slot,
                'status' => DocumentReviewStatus::Pending,
                'original_status' => $requirement->requires_original_verification ? DocumentReviewStatus::Pending : null,
            ])->setRelation('checkpointReviews', new EloquentCollection)->setRelation('requirement', $requirement);
            $attributes = [];

            if ($requirement->hasCheckpoints()) {
                foreach ($requirement->checkpoints as $checkpoint) {
                    $check = $input['checks'][$checkpoint->id] ?? null;
                    if (! is_array($check) || ! filled($check['status'] ?? null)) {
                        continue;
                    }
                    $status = DocumentReviewStatus::from($check['status']);
                    $remark = filled($check['remark'] ?? null) ? trim($check['remark']) : null;
                    $checkReview = $item->checkpointReviews->firstWhere('document_checkpoint_id', $checkpoint->id);
                    $isUnchanged = $checkReview === null
                        ? $status === DocumentReviewStatus::Pending && $remark === null
                        : $checkReview->reviewStatus() === $status && $checkReview->remark === $remark;
                    if ($isUnchanged) {
                        continue;
                    }
                    $old['checkpoints'][$key][$checkpoint->id] = $checkReview?->reviewStatus()->value ?? DocumentReviewStatus::Pending->value;
                    $new['checkpoints'][$key][$checkpoint->id] = $status->value;
                    $values = ['status' => $status, 'remark' => $remark, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()];
                    $checkReview === null
                        ? $item->checkpointReviews->push($item->checkpointReviews()->create($values + ['document_checkpoint_id' => $checkpoint->id]))
                        : $checkReview->update($values);
                }
                $status = TokenChecklistItem::aggregateStatus($requirement->checkpoints->map(fn (DocumentCheckpoint $checkpoint): DocumentReviewStatus => $item->checkpointStatus($checkpoint->id)));
                $remark = array_key_exists('remark', $input) ? (filled($input['remark']) ? trim($input['remark']) : null) : $item->remark;
            } else {
                $status = filled($input['status'] ?? null) ? DocumentReviewStatus::from($input['status']) : $item->reviewStatus();
                $remark = filled($input['remark'] ?? null) ? trim($input['remark']) : null;
            }

            if ($item->reviewStatus() !== $status || $item->remark !== $remark) {
                $attributes += ['status' => $status, 'remark' => $remark, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()];
                $old['documents'][$key] = $item->reviewStatus()->value;
                $new['documents'][$key] = $status->value;
            }
            if ($requirement->requires_original_verification && filled($input['original_status'] ?? null)) {
                $originalStatus = DocumentReviewStatus::from($input['original_status']);
                $originalRemark = filled($input['original_remark'] ?? null) ? trim($input['original_remark']) : null;
                if ($item->original_status !== $originalStatus || $item->original_remark !== $originalRemark) {
                    $attributes += ['original_status' => $originalStatus, 'original_remark' => $originalRemark, 'original_verified_by' => $reviewer->id, 'original_verified_at' => now()];
                    $old['originals'][$key] = $item->original_status?->value;
                    $new['originals'][$key] = $originalStatus->value;
                }
            }
            if ($attributes !== []) {
                $item->update($attributes);
            }
        }

        $payment = [
            'payment_status' => DocumentReviewStatus::from($review['payment_status']),
            'payment_remark' => filled($review['payment_remark'] ?? null) ? trim($review['payment_remark']) : null,
            'amount' => filled($review['amount'] ?? null) ? $review['amount'] : null,
            'receipt_number' => filled($review['receipt_number'] ?? null) ? trim($review['receipt_number']) : null,
        ];
        $currentPayment = [
            'payment_status' => $token->payment_status ?? DocumentReviewStatus::Pending,
            'payment_remark' => $token->payment_remark,
            'amount' => $token->amount === null ? null : (float) $token->amount,
            'receipt_number' => $token->receipt_number,
        ];
        if ($currentPayment['payment_status'] !== $payment['payment_status'] || $currentPayment['payment_remark'] !== $payment['payment_remark']
            || $currentPayment['amount'] !== ($payment['amount'] === null ? null : (float) $payment['amount']) || $currentPayment['receipt_number'] !== $payment['receipt_number']) {
            $token->update($payment + ['payment_verified_by' => $reviewer->id, 'payment_verified_at' => now(), 'updated_by' => $reviewer->id]);
            $old['payment'] = $currentPayment['payment_status']->value;
            $new['payment'] = $payment['payment_status']->value;
        }

        if ($new !== []) {
            AuditService::record('review-documents', 'tokens', $token, $old, $new);
        }
    }

    /**
     * Labels of applicable required rows not yet verified or marked not applicable. Approval waits for them.
     *
     * @return list<string>
     */
    public static function unsettledForApproval(Token $token): array
    {
        return self::rows($token->unsetRelation('checklistItems'))
            ->filter(fn (array $row): bool => $row['applies'] && self::isRequired($row['requirement'])
                && ! ($row['item']?->reviewStatus()->isSettled() ?? false))
            ->map(fn (array $row): string => $row['label'])
            ->values()
            ->all();
    }

    private static function itemKey(int $requirementId, int $slot): string
    {
        return $slot === 0 ? (string) $requirementId : $requirementId.'-'.$slot;
    }

    /**
     * @param  Collection<int, TokenChecklistItem>  $items
     * @return Collection<string, TokenChecklistItem>
     */
    private static function keyItems(Collection $items): Collection
    {
        return $items->keyBy(fn (TokenChecklistItem $item): string => self::itemKey($item->document_requirement_id, (int) $item->recommended_worker));
    }

    /**
     * The document a row may link: one of the user's attested demand letters for the token's company, or
     * a verified document of the same requirement on the user's earlier tokens for that company.
     */
    private static function linkableDocument(Token $token, DocumentRequirement $requirement, string $key, string $label, int $documentId, bool $isReuse, User $actor): Document
    {
        $choices = $isReuse
            ? self::reusableDocuments($actor, $requirement, $token->company_id, $token)
            : self::attestedDemandLetters($actor, $token->company_id);
        $document = $choices->firstWhere('id', $documentId);
        if ($document === null) {
            throw ValidationException::withMessages($isReuse
                ? ['reused_documents.'.$key => $label.': choose one of your verified documents for this company.']
                : ['attested_documents.'.$key => $label.': choose one of your attested demand letters for this company.']);
        }

        return $document;
    }

    /** @return list<UploadedFile> */
    private static function uploadedFiles(Request $request, string $key): array
    {
        $files = $request->file('documents.'.$key);

        return array_values(array_filter(is_array($files) ? $files : [$files], fn (mixed $file): bool => $file instanceof UploadedFile));
    }

    /** @param list<string> $storedPaths */
    private static function storeFile(Token $token, TokenChecklistItem $item, UploadedFile $file, int $version, User $actor, string $key, string $label, array &$storedPaths): Document
    {
        $path = 'documents/tokens/'.$token->id.'/checklist/'.$file->hashName().'.enc';
        if (! Storage::disk('local')->put($path, Crypt::encryptString($file->get()))) {
            throw ValidationException::withMessages(['documents.'.$key => 'The '.$label.' file could not be stored. Try again.']);
        }
        $storedPaths[] = $path;

        return Document::create([
            'token_id' => $token->id, 'token_checklist_item_id' => $item->id, 'type' => Document::CHECKLIST_TYPE,
            'version' => $version, 'original_name' => $file->getClientOriginalName(), 'path' => $path,
            'mime_type' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $actor->id,
        ]);
    }

    /**
     * A draft that switched category keeps none of the previous category's documents.
     *
     * @param  Collection<string, TokenChecklistItem>  $items
     */
    private static function discardOtherCategoryDocuments(Token $token, Collection $items): void
    {
        $categoryRequirementIds = $token->category->documentRequirements->modelKeys();
        foreach ($items as $key => $item) {
            if (in_array($item->document_requirement_id, $categoryRequirementIds, true)) {
                continue;
            }
            $item->documents()->update(['superseded_at' => now()]);
            $item->update(['attested_document_id' => null, 'exception_reason' => null]);
            $items->forget($key);
        }
    }
}
