<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One change of a token's "Send to BOESL" or token status, with who, when and the note. */
class TokenStatusHistory extends Model
{
    protected $guarded = [];

    public function token(): BelongsTo
    {
        return $this->belongsTo(Token::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by')->withTrashed();
    }
}
