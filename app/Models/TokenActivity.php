<?php

namespace App\Models;

use App\TokenActivityEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TokenActivity extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['event' => TokenActivityEvent::class, 'changes' => 'array'];
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(Token::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }

    public function actorAgency(): BelongsTo
    {
        return $this->belongsTo(Agency::class, 'actor_agency_id')->withTrashed();
    }

    public function actorCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'actor_company_id')->withTrashed();
    }

    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id')->withTrashed();
    }

    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id')->withTrashed();
    }

    public function toAgency(): BelongsTo
    {
        return $this->belongsTo(Agency::class, 'to_agency_id')->withTrashed();
    }

    public function toCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'to_company_id')->withTrashed();
    }

    public function feedback(): BelongsTo
    {
        return $this->belongsTo(TokenFeedback::class, 'token_feedback_id');
    }
}
