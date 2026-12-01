<?php

namespace App\Models;

use App\DocumentReviewStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A token's copy of one required document: the files the agency or company uploaded (or the attested
 * demand letter they chose) and the High Commission's review of it.
 */
class TokenChecklistItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => DocumentReviewStatus::class,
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

    public function attestedDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'attested_document_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    public function originalVerifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'original_verified_by')->withTrashed();
    }

    /** Whether a file was uploaded or an attested demand letter was chosen. */
    public function isProvided(): bool
    {
        return $this->attested_document_id !== null || $this->documents->isNotEmpty();
    }

    public function reviewStatus(): DocumentReviewStatus
    {
        return $this->status ?? DocumentReviewStatus::Pending;
    }
}
