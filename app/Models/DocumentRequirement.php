<?php

namespace App\Models;

use Database\Factories\DocumentRequirementFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One document a token category requires, as configured on the category's checklist. */
class DocumentRequirement extends Model
{
    /** @use HasFactory<DocumentRequirementFactory> */
    use HasFactory;

    /** Size limits an administrator may choose, in megabytes. */
    public const MAX_FILE_SIZE_LIMIT_MB = 50;

    protected $fillable = [
        'token_category_id',
        'name',
        'description',
        'checklist_reference',
        'instructions',
        'is_required',
        'allows_multiple_files',
        'max_file_size_mb',
        'required_above_workers',
        'accepts_attested_demand_letter',
        'requires_original_verification',
        'is_sensitive',
        'per_recommended_worker',
        'allows_exception',
        'reusable_for_company',
        'provides_demand_letter',
        'display_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'allows_multiple_files' => 'boolean',
            'max_file_size_mb' => 'integer',
            'required_above_workers' => 'integer',
            'accepts_attested_demand_letter' => 'boolean',
            'requires_original_verification' => 'boolean',
            'is_sensitive' => 'boolean',
            'per_recommended_worker' => 'boolean',
            'allows_exception' => 'boolean',
            'reusable_for_company' => 'boolean',
            'provides_demand_letter' => 'boolean',
            'display_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TokenCategory::class, 'token_category_id');
    }

    public function checklistItems(): HasMany
    {
        return $this->hasMany(TokenChecklistItem::class);
    }

    /** The checklist lines the High Commission checks one by one inside this upload section. */
    public function checkpoints(): HasMany
    {
        return $this->hasMany(DocumentCheckpoint::class)->orderBy('display_order')->orderBy('id');
    }

    /** Whether the section is reviewed line by line, its status following from its checkpoints. */
    public function hasCheckpoints(): bool
    {
        return $this->checkpoints->isNotEmpty();
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** Whether this document belongs to an application for the given number of workers. */
    public function appliesTo(?int $workers): bool
    {
        return $this->required_above_workers === null
            || ($workers !== null && $workers > $this->required_above_workers);
    }

    public function maxFileSizeKilobytes(): int
    {
        return $this->max_file_size_mb * 1024;
    }

    /** "PDF only, up to 10 MB" with "per file" when several files may be uploaded. */
    public function fileRuleSummary(): string
    {
        return 'PDF only, up to '.$this->max_file_size_mb.' MB'.($this->allows_multiple_files ? ' per file. You can upload several files, for example one per worker.' : '.');
    }
}
