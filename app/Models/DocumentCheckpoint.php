<?php

namespace App\Models;

use Database\Factories\DocumentCheckpointFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the printed checklist inside an upload section, such as "Authorization letter" in
 * "Demand letters and authorization". The High Commission checks each line of a section separately.
 */
class DocumentCheckpoint extends Model
{
    /** @use HasFactory<DocumentCheckpointFactory> */
    use HasFactory;

    protected $fillable = [
        'document_requirement_id',
        'checklist_reference',
        'label',
        'display_order',
    ];

    protected function casts(): array
    {
        return ['display_order' => 'integer'];
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(DocumentRequirement::class, 'document_requirement_id');
    }
}
