<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Document extends Model
{
    use SoftDeletes;

    /** documents.type of a file uploaded for a category's required-document checklist. */
    public const CHECKLIST_TYPE = 'checklist';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['superseded_at' => 'datetime'];
    }

    public function worker()
    {
        return $this->belongsTo(Worker::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by')->withTrashed();
    }

    public function token()
    {
        return $this->belongsTo(Token::class);
    }

    public function checklistItem(): BelongsTo
    {
        return $this->belongsTo(TokenChecklistItem::class, 'token_checklist_item_id');
    }

    /** Passport and wage-record files are restricted to administrators and the owning agency or company. */
    public function isRestricted(): bool
    {
        return (bool) $this->checklistItem?->requirement?->is_sensitive;
    }
}
