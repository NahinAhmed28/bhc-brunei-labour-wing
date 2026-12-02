<?php

namespace App\Models;

use App\DocumentReviewStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The High Commission's check of one checklist line (a DocumentCheckpoint) on one token's upload section. */
class TokenChecklistCheckpoint extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => DocumentReviewStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(TokenChecklistItem::class, 'token_checklist_item_id');
    }

    public function checkpoint(): BelongsTo
    {
        return $this->belongsTo(DocumentCheckpoint::class, 'document_checkpoint_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    public function reviewStatus(): DocumentReviewStatus
    {
        return $this->status ?? DocumentReviewStatus::Pending;
    }
}
