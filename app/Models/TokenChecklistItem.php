<?php

namespace App\Models;

use App\DocumentReviewStatus;
use App\Services\TokenChecklistService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A token's copy of one required document: the files the agency uploaded (or the document on another
 * token they linked instead: an attested demand letter or a reused verified company document), or their
 * reason for not having it, and the High Commission's review of it. recommended_worker is 0 for a
 * normal section and 1..Token::MAX_RECOMMENDED_WORKERS for that recommended worker's copy of a
 * per-worker section.
 */
class TokenChecklistItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => DocumentReviewStatus::class,
            'recommended_worker' => 'integer',
            'original_status' => DocumentReviewStatus::class,
            'reviewed_at' => 'datetime',
            'original_verified_at' => 'datetime',
        ];
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(Token::class)->withDrafts();
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(DocumentRequirement::class, 'document_requirement_id');
    }

    /** The current files. Replaced or removed files are superseded and kept for the audit trail. */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class)->whereNull('superseded_at')->orderBy('id');
    }

    /** Files that were replaced or removed, newest first. */
    public function supersededDocuments(): HasMany
    {
        return $this->hasMany(Document::class)->whereNotNull('superseded_at')->latest('superseded_at')->latest('id');
    }

    /** The linked document on another token: an attested demand letter, or a reused verified company document. */
    public function attestedDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'attested_document_id');
    }

    /** The High Commission's check of each checklist line of this section. */
    public function checkpointReviews(): HasMany
    {
        return $this->hasMany(TokenChecklistCheckpoint::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    public function originalVerifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'original_verified_by')->withTrashed();
    }

    /** Whether a file was uploaded or a document on another token was linked. */
    public function isProvided(): bool
    {
        return $this->attested_document_id !== null || $this->documents->isNotEmpty();
    }

    /** Whether the agency explained why a document that may be explained instead is not available. */
    public function hasException(): bool
    {
        return ! $this->isProvided() && filled($this->exception_reason)
            && $this->requirement !== null && TokenChecklistService::acceptsException($this->requirement);
    }

    public function reviewStatus(): DocumentReviewStatus
    {
        return $this->status ?? DocumentReviewStatus::Pending;
    }

    /**
     * The review status of the section's checkpoint with that id; a checkpoint not reviewed yet is pending.
     */
    public function checkpointStatus(int $checkpointId): DocumentReviewStatus
    {
        return $this->checkpointReviews->firstWhere('document_checkpoint_id', $checkpointId)?->reviewStatus() ?? DocumentReviewStatus::Pending;
    }

    /**
     * A section reviewed line by line is missing when any line is missing, otherwise invalid when any is
     * invalid, otherwise pending while any line is pending, not applicable when every line is, and verified.
     *
     * @param  iterable<DocumentReviewStatus>  $statuses
     */
    public static function aggregateStatus(iterable $statuses): DocumentReviewStatus
    {
        $statuses = collect($statuses);

        return match (true) {
            $statuses->isEmpty() => DocumentReviewStatus::Pending,
            $statuses->contains(DocumentReviewStatus::Missing) => DocumentReviewStatus::Missing,
            $statuses->contains(DocumentReviewStatus::Invalid) => DocumentReviewStatus::Invalid,
            $statuses->contains(DocumentReviewStatus::Pending) => DocumentReviewStatus::Pending,
            $statuses->every(fn (DocumentReviewStatus $status): bool => $status === DocumentReviewStatus::NotApplicable) => DocumentReviewStatus::NotApplicable,
            default => DocumentReviewStatus::Verified,
        };
    }

    /**
     * Keeps the status of a section with checkpoints equal to the aggregate of its checkpoints (pending
     * for a checkpoint not reviewed yet), so needsCorrection() and isSettled() read the whole section.
     * A section without checkpoints keeps the status the officer set.
     */
    public function syncStatusFromCheckpoints(): DocumentReviewStatus
    {
        $checkpoints = $this->requirement?->checkpoints ?? collect();
        if ($checkpoints->isEmpty()) {
            return $this->reviewStatus();
        }

        $status = self::aggregateStatus($checkpoints->map(fn (DocumentCheckpoint $checkpoint): DocumentReviewStatus => $this->checkpointStatus($checkpoint->id)));
        if ($this->reviewStatus() !== $status || $this->status === null) {
            $this->update(['status' => $status]);
        }

        return $status;
    }

    /**
     * After the agency replaced or explained a section the High Commission marked missing or invalid:
     * checkpoints marked missing or invalid go back to pending (verified ones stay), and the section
     * becomes pending (or follows its checkpoints) for the officer to check again.
     */
    public function reopenForReview(): void
    {
        if (! ($this->requirement?->hasCheckpoints() ?? false)) {
            $this->update(['status' => DocumentReviewStatus::Pending]);

            return;
        }

        $this->checkpointReviews()->whereIn('status', [DocumentReviewStatus::Missing->value, DocumentReviewStatus::Invalid->value])
            ->update(['status' => DocumentReviewStatus::Pending->value]);
        $this->load('checkpointReviews');
        $this->syncStatusFromCheckpoints();
    }
}
