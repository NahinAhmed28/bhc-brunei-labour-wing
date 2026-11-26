<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TokenFeedback extends Model
{
    protected $table = 'token_feedback';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime', 'resubmitted_at' => 'datetime', 'round' => 'integer'];
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(Token::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
