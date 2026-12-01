<?php

namespace App\Services;

use App\DocumentReviewStatus;
use App\Models\Document;
use App\Models\DocumentRequirement;
use App\Models\Token;
use App\Models\TokenChecklistItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The required-document checklist of a token: which documents apply, what the agency or company
 * uploaded, what is still missing, and the High Commission's review of each document.
 */
class TokenChecklistService
{
    /**
     * Rows for the token's category in checklist order. Documents that no longer apply (fewer workers,
     * or a deactivated requirement) stay listed only when something was uploaded for them.
     *
     * @return Collection<int, array{requirement: DocumentRequirement, item: ?TokenChecklistItem, applies: bool, open: bool}>
     */
    public static function rows(Token $token): Collection
    {
        $token->loadMissing([
            'category.documentRequirements',
            'checklistItems.documents.uploader', 'checklistItems.supersededDocuments',
            'checklistItems.attestedDocument.token', 'checklistItems.reviewer', 'checklistItems.originalVerifier',
        ]);
        $items = $token->checklistItems->keyBy('document_requirement_id');
        $workers = $token->workerQuantity();
        $isSentBack = ! $token->is_draft && $token->isSentBackForUpdate();

        return ($token->category?->documentRequirements ?? new EloquentCollection)
            ->map(function (DocumentRequirement $requirement) use ($token, $items, $workers, $isSentBack): ?array {
                $item = $items->get($requirement->id);
                $applies = $requirement->is_active && $requirement->appliesTo($workers);
                if (! $applies && ! $item?->isProvided()) {
                    return null;
                }

                return [
                    'requirement' => $requirement,
                    'item' => $item,
                    'applies' => $applies,
                    'open' => $token->is_draft || ($isSentBack && self::isOpenForCorrection($item, $applies)),
                ];
            })
            ->filter()
            ->values();
    }

    /** On a returned token, only applicable documents marked missing or invalid, or not provided yet, may change. */
    public static function isOpenForCorrection(?TokenChecklistItem $item, bool $applies): bool
    {
        return $applies && ($item === null || ! $item->isProvided() || $item->reviewStatus()->needsCorrection());
    }

    /**
     * Demand letters the High Commission accepted on Demand Letter Submission tokens the user can see,
     * newest first, each with its token loaded. $companyId keeps only letters for that company.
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
            ->with(['company', 'documents' => fn ($documents) => $documents->whereNull('worker_id')->where('type', 'demand-letter')->orderByDesc('version')->orderByDesc('id')])
            ->latest('id')
            ->get()
            ->map(fn (Token $token): ?Document => $token->documents->first()?->setRelation('token', $token))
            ->filter()
            ->values();
    }

    /**
     * Applies the checklist part of a portal form: removed files, the attested demand letter choice and
     * new uploads. A single-file document is replaced by its new upload; a multi-file document gains the
     * new files. Replaced and removed files are superseded, never deleted. Drafts may change any document,
     * a returned token only the documents open for correction.
     *
     * @param  list<string>  $storedPaths  Files stored by this call, for the caller to delete if its transaction fails.
     * @return list<array<string, mixed>> The changes, in the shape TokenJourneyService records for document activity.
     */
    public static function saveDocuments(Token $token, Request $request, User $actor, array &$storedPaths): array
    {
        $token->loadMissing('category.documentRequirements');
        $items = $token->checklistItems()->with('documents')->get()->keyBy('document_requirement_id');
        $workers = $token->workerQuantity();
        $removeIds = array_map('intval', (array) $request->input('remove_documents', []));
        $changes = [];

        if ($token->is_draft) {
            self::discardOtherCategoryDocuments($token, $items);
        }

        foreach ($token->category->documentRequirements->where('is_active', true) as $requirement) {
            $item = $items->get($requirement->id);
            $files = self::uploadedFiles($request, $requirement);
            $attestedId = $requirement->accepts_attested_demand_letter ? ($request->integer('attested_documents.'.$requirement->id) ?: null) : null;
            $clearsAttested = $item?->attested_document_id !== null && $attestedId === null
                && ($files !== [] || $request->input('attested_source.'.$requirement->id) === 'upload');
            $removals = $item?->documents->whereIn('id', $removeIds) ?? new EloquentCollection;

            if ($files === [] && $removals->isEmpty() && ! $clearsAttested && ($attestedId === null || $attestedId === $item?->attested_document_id)) {
                continue;
            }

            if (! $token->is_draft && ! self::isOpenForCorrection($item, $requirement->appliesTo($workers))) {
                throw ValidationException::withMessages(['documents.'.$requirement->id => $requirement->name.' is not open for correction.']);
            }

            $item ??= $token->checklistItems()->create([
                'document_requirement_id' => $requirement->id,
                'status' => DocumentReviewStatus::Pending,
                'original_status' => $requirement->requires_original_verification ? DocumentReviewStatus::Pending : null,
            ])->setRelation('documents', new EloquentCollection);

            // Files that stop being current: the ones ticked for removal, every uploaded copy once an attested
            // letter is chosen, and the current file of a single-file document that gets a new upload.
            $superseded = $removals;
            $replaced = null;
            if ($attestedId !== null) {
                $files = [];
                $superseded = $item->documents;
                $item->update(['attested_document_id' => $attestedId]);
                $letter = Document::with('token')->find($attestedId);
                $changes[] = ['type' => Document::CHECKLIST_TYPE, 'label' => $requirement->name, 'name' => 'Attested demand letter '.$letter?->token?->token_number,
                    'version' => null, 'replaced_version' => null, 'document_id' => $attestedId, 'replaced_document_id' => null, 'token_id' => $letter?->token_id, 'attested' => true];
                AuditService::record('choose-attested-letter', 'documents', $item, [], ['token_id' => $token->id, 'requirement_id' => $requirement->id, 'document_id' => $attestedId]);
            } elseif ($clearsAttested) {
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
                $changes[] = ['type' => Document::CHECKLIST_TYPE, 'label' => $requirement->name, 'name' => $document->original_name, 'version' => (int) $document->version,
                    'replaced_version' => null, 'document_id' => $document->id, 'replaced_document_id' => null, 'removed' => true];
                AuditService::record('remove-document', 'documents', $document, [], ['token_id' => $token->id, 'requirement_id' => $requirement->id, 'version' => (int) $document->version]);
            }

            $version = (int) Document::withTrashed()->where('token_checklist_item_id', $item->id)->max('version');
            foreach ($files as $file) {
                $document = self::storeFile($token, $item, $file, ++$version, $actor, $requirement, $storedPaths);
                $changes[] = ['type' => Document::CHECKLIST_TYPE, 'label' => $requirement->name, 'name' => $document->original_name, 'version' => $version,
                    'replaced_version' => $replaced === null ? null : (int) $replaced->version, 'document_id' => $document->id, 'replaced_document_id' => $replaced?->id];
                AuditService::record($replaced === null ? 'upload-document' : 'replace-document', 'documents', $document,
                    $replaced === null ? [] : ['document_id' => $replaced->id, 'version' => (int) $replaced->version],
                    ['token_id' => $token->id, 'requirement_id' => $requirement->id, 'version' => $version]);
            }

            if (! $token->is_draft) {
                $item->update(['status' => DocumentReviewStatus::Pending]);
            }
        }

        return $changes;
    }

    /**
     * What still stops the token from being submitted or resubmitted, keyed for the form's error bag:
     * an applicable required document with nothing provided, or one the High Commission marked missing
     * or invalid that has not been replaced since.
     *
     * @return array<string, string>
     */
    public static function missingForSubmission(Token $token): array
    {
        $token->loadMissing('category.documentRequirements');
        $items = $token->checklistItems()->with('documents')->get()->keyBy('document_requirement_id');
        $workers = $token->workerQuantity();
        $errors = [];

        foreach ($token->category->documentRequirements as $requirement) {
            if (! $requirement->is_active || ! $requirement->appliesTo($workers)) {
                continue;
            }
            $item = $items->get($requirement->id);
            if ($item?->reviewStatus()->needsCorrection()) {
                $errors['documents.'.$requirement->id] = 'Replace the '.$requirement->name.' document marked '.strtolower($item->reviewStatus()->label()).' by the High Commission.';
            } elseif ($requirement->is_required && ! $item?->isProvided()) {
                $errors['documents.'.$requirement->id] = $requirement->accepts_attested_demand_letter
                    ? 'Choose an attested demand letter or upload a copy for '.$requirement->name.'.'
                    : 'Upload the '.$requirement->name.' document.';
            }
        }

        return $errors;
    }

    /** Creates the review row of every applicable document that does not have one yet. */
    public static function syncItems(Token $token): void
    {
        $token->loadMissing('category.documentRequirements');
        $existing = $token->checklistItems()->pluck('document_requirement_id')->all();
        $workers = $token->workerQuantity();

        foreach ($token->category->documentRequirements as $requirement) {
            if (! $requirement->is_active || ! $requirement->appliesTo($workers) || in_array($requirement->id, $existing, true)) {
                continue;
            }
            $token->checklistItems()->create([
                'document_requirement_id' => $requirement->id,
                'status' => DocumentReviewStatus::Pending,
                'original_status' => $requirement->requires_original_verification ? DocumentReviewStatus::Pending : null,
            ]);
        }
    }

    /**
     * Saves the High Commission's review: each document's online check and remark, each original's check,
     * and the payment check. The audit keeps statuses only, because remarks are feedback for the agency or company.
     *
     * @param  array{items?: array<int|string, array<string, mixed>>, payment_status: string, payment_remark?: ?string, amount?: mixed, receipt_number?: ?string}  $review
     */
    public static function saveReview(Token $token, array $review, User $reviewer): void
    {
        $old = [];
        $new = [];

        foreach (self::rows($token) as ['requirement' => $requirement, 'item' => $item]) {
            $input = $review['items'][$requirement->id] ?? null;
            if (! is_array($input)) {
                continue;
            }
            $item ??= $token->checklistItems()->create([
                'document_requirement_id' => $requirement->id,
                'status' => DocumentReviewStatus::Pending,
                'original_status' => $requirement->requires_original_verification ? DocumentReviewStatus::Pending : null,
            ]);
            $status = DocumentReviewStatus::from($input['status']);
            $remark = filled($input['remark'] ?? null) ? trim($input['remark']) : null;
            $attributes = [];
            if ($item->reviewStatus() !== $status || $item->remark !== $remark) {
                $attributes += ['status' => $status, 'remark' => $remark, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()];
                $old['documents'][$requirement->id] = $item->reviewStatus()->value;
                $new['documents'][$requirement->id] = $status->value;
            }
            if ($requirement->requires_original_verification && filled($input['original_status'] ?? null)) {
                $originalStatus = DocumentReviewStatus::from($input['original_status']);
                $originalRemark = filled($input['original_remark'] ?? null) ? trim($input['original_remark']) : null;
                if ($item->original_status !== $originalStatus || $item->original_remark !== $originalRemark) {
                    $attributes += ['original_status' => $originalStatus, 'original_remark' => $originalRemark, 'original_verified_by' => $reviewer->id, 'original_verified_at' => now()];
                    $old['originals'][$requirement->id] = $item->original_status?->value;
                    $new['originals'][$requirement->id] = $originalStatus->value;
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
     * Names of applicable required documents not yet verified or marked not applicable. Approval waits for them.
     *
     * @return list<string>
     */
    public static function unsettledForApproval(Token $token): array
    {
        return self::rows($token->unsetRelation('checklistItems'))
            ->filter(fn (array $row): bool => $row['applies'] && $row['requirement']->is_required
                && ! ($row['item']?->reviewStatus()->isSettled() ?? false))
            ->map(fn (array $row): string => $row['requirement']->name)
            ->values()
            ->all();
    }

    /** @return list<UploadedFile> */
    private static function uploadedFiles(Request $request, DocumentRequirement $requirement): array
    {
        $files = $request->file('documents.'.$requirement->id);

        return array_values(array_filter(is_array($files) ? $files : [$files], fn (mixed $file): bool => $file instanceof UploadedFile));
    }

    /** @param list<string> $storedPaths */
    private static function storeFile(Token $token, TokenChecklistItem $item, UploadedFile $file, int $version, User $actor, DocumentRequirement $requirement, array &$storedPaths): Document
    {
        $path = $file->store('documents/tokens/'.$token->id.'/checklist', 'local');
        if ($path === false) {
            throw ValidationException::withMessages(['documents.'.$requirement->id => 'The '.$requirement->name.' file could not be stored. Try again.']);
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
     * @param  Collection<int, TokenChecklistItem>  $items
     */
    private static function discardOtherCategoryDocuments(Token $token, Collection $items): void
    {
        $categoryRequirementIds = $token->category->documentRequirements->modelKeys();
        foreach ($items as $requirementId => $item) {
            if (in_array($requirementId, $categoryRequirementIds, true)) {
                continue;
            }
            $item->documents()->update(['superseded_at' => now()]);
            $item->update(['attested_document_id' => null]);
            $items->forget($requirementId);
        }
    }
}
