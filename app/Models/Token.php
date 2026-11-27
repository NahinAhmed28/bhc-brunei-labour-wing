<?php

namespace App\Models;

use App\TokenActivityEvent;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Token extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    /** "Send to BOESL" options; pending is the initial value. */
    public const BOESL_STATUSES = ['pending', 'sent', 'rejected', 'returned'];

    /** Token status (file_status) options; pending is the initial value. "cancelled" is set only by the Cancel action. */
    public const TOKEN_STATUSES = ['pending', 'approved', 'rejected', 'returned'];

    /** Token statuses that need a note saying why. */
    public const TOKEN_STATUSES_NEEDING_NOTE = ['rejected', 'returned'];

    public static function statusLabel(?string $status): string
    {
        return $status === null || $status === '' ? '—' : ucwords(str_replace(['-', '_'], ' ', $status));
    }

    /** "Send to BOESL" label: sent reads "Sent to BOESL"; the others are Pending, Rejected, Returned. */
    public static function boeslLabel(?string $status): string
    {
        return $status === 'sent' ? 'Sent to BOESL' : self::statusLabel($status);
    }

    public static function statusBadge(?string $status): string
    {
        return match ($status) {
            'sent', 'approved' => 'status-success',
            'rejected', 'cancelled' => 'status-danger',
            'returned' => 'status-info',
            default => 'status-warning',
        };
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(TokenStatusHistory::class)->latest('id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(TokenActivity::class);
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(TokenFeedback::class)->orderBy('round');
    }

    public function openFeedback(): HasMany
    {
        return $this->feedback()->whereNull('resolved_at');
    }

    #[Scope]
    protected function visibleToPortal(Builder $query, User $user): void
    {
        if ($user->isAgency() && $user->agency_id) {
            $query->where('agency_id', $user->agency_id);
        } elseif ($user->isCompany() && $user->company_id) {
            $query->where('company_id', $user->company_id);
        } else {
            $query->whereRaw('0 = 1');
        }
    }

    public function isPortalLocked(): bool
    {
        return $this->accepted_at !== null || $this->file_status === 'approved'
            || $this->cancelled_at !== null || $this->file_status === 'cancelled';
    }

    /** Whether the High Commission sent the token back with feedback that the agency or company has not resubmitted yet. */
    public function isSentBackForUpdate(): bool
    {
        if ($this->relationLoaded('feedback')) {
            return $this->feedback->contains(fn (TokenFeedback $feedback): bool => $feedback->resolved_at === null && $feedback->resubmitted_at === null);
        }

        return $this->openFeedback()->whereNull('resubmitted_at')->exists();
    }

    public function isPortalSubmission(): bool
    {
        return $this->submitted_via === 'portal';
    }

    #[Scope]
    protected function waitingForReceipt(Builder $query): void
    {
        $query->whereNull('received_at')->where(function (Builder $waiting): void {
            $waiting->where('submitted_via', 'portal')->orWhere(function (Builder $resubmitted): void {
                $resubmitted->whereNull('current_holder_id')->whereHas('activities', fn (Builder $activities): Builder => $activities->where('event', TokenActivityEvent::Resubmitted));
            });
        });
    }

    public function isAwaitingReceipt(): bool
    {
        if ($this->received_at !== null) {
            return false;
        }

        return $this->isPortalSubmission() || ($this->current_holder_id === null
            && (array_key_exists('has_portal_resubmission', $this->getAttributes())
                ? (bool) $this->has_portal_resubmission
                : ($this->relationLoaded('activities')
                ? $this->activities->contains('event', TokenActivityEvent::Resubmitted)
                : $this->activities()->where('event', TokenActivityEvent::Resubmitted)->exists())));
    }

    public function portalSubmitterLabel(): string
    {
        return $this->creator?->isCompany() ? 'company' : 'agency';
    }

    public static function randomNumber(TokenCategory $category): string
    {
        $prefix = (string) Str::of($category->code)->upper()->replaceMatches('/[^A-Z0-9]+/', '');

        do {
            $tokenNumber = ($prefix !== '' ? $prefix : 'TOKEN').'-'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        } while (self::withTrashed()->where('token_number', $tokenNumber)->exists());

        return $tokenNumber;
    }

    protected function casts(): array
    {
        return [
            'received_on' => 'date',
            'boesl_date' => 'date',
            'site_visit_date' => 'date',
            'pre_selected' => 'boolean',
            'site_visit_required' => 'boolean',
            'cancelled_at' => 'datetime',
            'received_at' => 'datetime',
            'accepted_at' => 'datetime',
            'amount' => 'decimal:2',
            'required_visa_attestation' => 'integer',
            'required_worker_changes' => 'integer',
        ];
    }

    public function isVA(): bool
    {
        return $this->category?->isVisaAttestation() ?? false;
    }

    public function isDemandLetterSubmission(): bool
    {
        return $this->category?->isDemandLetterSubmission() ?? false;
    }

    public function isChangePreWorker(): bool
    {
        return $this->category?->isChangePreWorker() ?? false;
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }

    public function category()
    {
        return $this->belongsTo(TokenCategory::class, 'token_category_id');
    }

    public function currentDesk()
    {
        return $this->belongsTo(Desk::class, 'current_desk_id');
    }

    public function currentHolder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'current_holder_id');
    }

    public function workers()
    {
        return $this->hasMany(Worker::class);
    }

    public function deskHistories()
    {
        return $this->hasMany(TokenDeskHistory::class)->latest('arrived_at');
    }

    public function transferHistories(): HasMany
    {
        return $this->hasMany(TokenTransferHistory::class)->latest('transferred_at');
    }

    public function latestTransfer(): HasOne
    {
        return $this->hasOne(TokenTransferHistory::class)->ofMany(['transferred_at' => 'max', 'id' => 'max']);
    }

    #[Scope]
    protected function onDeskOf(Builder $query, int|Expression $holder): void
    {
        $query->where(function (Builder $query) use ($holder): void {
            $query->whereHas('latestTransfer', fn (Builder $transfer): Builder => $transfer->where('new_holder_id', $holder))
                ->orWhere(function (Builder $legacyTokens) use ($holder): void {
                    $legacyTokens->doesntHave('transferHistories')->where('current_holder_id', $holder);
                });
        });
    }

    public function documents()
    {
        return $this->hasMany(Document::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
