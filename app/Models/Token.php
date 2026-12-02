<?php

namespace App\Models;

use App\DocumentReviewStatus;
use App\TokenActivityEvent;
use App\TokenSubmissionStatus;
use Carbon\CarbonInterface;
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

    /** Name of the global scope that hides portal drafts from every query that does not ask for them. */
    public const SUBMITTED_SCOPE = 'submitted';

    /** A non-visa application may recommend up to this many workers, each with their own documents. */
    public const MAX_RECOMMENDED_WORKERS = 2;

    protected $guarded = [];

    /**
     * Portal drafts belong to the agency until they are submitted, so staff pages,
     * reports, counts and the Applicant Entry sync never see them. Portal code opts in with withDrafts().
     */
    protected static function booted(): void
    {
        static::addGlobalScope(self::SUBMITTED_SCOPE, function (Builder $query): void {
            $query->where($query->qualifyColumn('is_draft'), false);
        });
    }

    #[Scope]
    protected function withDrafts(Builder $query): void
    {
        $query->withoutGlobalScope(self::SUBMITTED_SCOPE);
    }

    /**
     * Portal routes must reach their owner's drafts (the token policy then checks ownership);
     * staff routes keep the global scope, so a draft is not found there.
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $query = parent::resolveRouteBindingQuery($query, $value, $field);

        return request()->routeIs('portal.*') ? $query->withoutGlobalScope(self::SUBMITTED_SCOPE) : $query;
    }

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
        } else {
            $query->whereRaw('0 = 1');
        }
    }

    /** Accepted, rejected and cancelled tokens are final, so the agency cannot change them. */
    public function isPortalLocked(): bool
    {
        return $this->accepted_at !== null || $this->file_status === 'approved'
            || $this->file_status === 'rejected'
            || $this->cancelled_at !== null || $this->file_status === 'cancelled';
    }

    /**
     * Draft -> Submitted -> Returned for correction -> Resubmitted -> Approved / Rejected.
     * Lists may preload action_needed_count and has_resubmission to avoid a query per token.
     */
    public function submissionStatus(): TokenSubmissionStatus
    {
        if ($this->is_draft) {
            return TokenSubmissionStatus::Draft;
        }

        if ($this->cancelled_at !== null || $this->file_status === 'cancelled') {
            return TokenSubmissionStatus::Cancelled;
        }

        if ($this->file_status === 'rejected') {
            return TokenSubmissionStatus::Rejected;
        }

        if ($this->file_status === 'approved' || $this->accepted_at !== null) {
            return TokenSubmissionStatus::Approved;
        }

        $isSentBack = array_key_exists('action_needed_count', $this->getAttributes())
            ? (int) $this->action_needed_count > 0
            : $this->isSentBackForUpdate();
        if ($isSentBack) {
            return TokenSubmissionStatus::ReturnedForCorrection;
        }

        return $this->wasResubmitted() ? TokenSubmissionStatus::Resubmitted : TokenSubmissionStatus::Submitted;
    }

    public function wasResubmitted(): bool
    {
        if (array_key_exists('has_resubmission', $this->getAttributes())) {
            return (bool) $this->has_resubmission;
        }

        if ($this->relationLoaded('feedback')) {
            return $this->feedback->contains(fn (TokenFeedback $feedback): bool => $feedback->resubmitted_at !== null);
        }

        return $this->feedback()->whereNotNull('resubmitted_at')->exists();
    }

    /** The category-specific number of workers (demanded, visa attestations or worker changes). */
    public function workerQuantity(): ?int
    {
        $field = $this->category?->workerQuantityField();

        return $field === null || $this->$field === null ? null : (int) $this->$field;
    }

    public function supportsRecommendedWorkers(): bool
    {
        return $this->category?->supportsRecommendedWorkers() ?? false;
    }

    /** How many recommended workers this application has documents for; 0 for Visa Attestation. */
    public function recommendedWorkerCount(): int
    {
        if (! $this->supportsRecommendedWorkers() || $this->recommended_workers === null) {
            return 0;
        }

        return max(0, min(self::MAX_RECOMMENDED_WORKERS, (int) $this->recommended_workers));
    }

    /** When the application reached the High Commission; tokens from before drafts use their creation time. */
    public function submittedOn(): ?CarbonInterface
    {
        return $this->submitted_at ?? $this->created_at;
    }

    /** Whether the High Commission sent the token back with feedback that the agency has not resubmitted yet. */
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

    /**
     * The staff page this token belongs on. Administrators review a token that is not received yet on
     * tokens.show and work on a received one on tokens.edit; other staff only have the details page.
     */
    public function staffUrl(User $user): string
    {
        return route($user->isAdmin() && ! $this->isAwaitingReceipt() ? 'tokens.edit' : 'tokens.show', $this);
    }

    public static function randomNumber(TokenCategory $category): string
    {
        $prefix = (string) Str::of($category->code)->upper()->replaceMatches('/[^A-Z0-9]+/', '');

        do {
            $tokenNumber = ($prefix !== '' ? $prefix : 'TOKEN').'-'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        } while (self::withTrashed()->withDrafts()->where('token_number', $tokenNumber)->exists());

        return $tokenNumber;
    }

    protected function casts(): array
    {
        return [
            'received_on' => 'date',
            'boesl_date' => 'date',
            'site_visit_date' => 'date',
            'pre_selected' => 'boolean',
            'recommended_workers' => 'integer',
            'site_visit_required' => 'boolean',
            'cancelled_at' => 'datetime',
            'received_at' => 'datetime',
            'accepted_at' => 'datetime',
            'amount' => 'decimal:2',
            'required_visa_attestation' => 'integer',
            'required_worker_changes' => 'integer',
            'is_draft' => 'boolean',
            'submitted_at' => 'datetime',
            'payment_status' => DocumentReviewStatus::class,
            'payment_verified_at' => 'datetime',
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

    public function checklistItems(): HasMany
    {
        return $this->hasMany(TokenChecklistItem::class);
    }

    public function paymentVerifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_verified_by')->withTrashed();
    }

    /** Deleted agency logins keep their name on the tokens they created. */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }
}
