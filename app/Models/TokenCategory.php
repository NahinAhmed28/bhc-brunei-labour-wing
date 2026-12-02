<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TokenCategory extends Model
{
    protected $fillable = [
        'name',
        'code',
        'description',
        'default_fee',
        'is_active',
        'display_order',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'default_fee' => 'decimal:2'];
    }

    public function isDemandLetterSubmission(): bool
    {
        return strtoupper($this->code) === 'DLS';
    }

    public function isVisaAttestation(): bool
    {
        return strtoupper($this->code) === 'VA';
    }

    public function supportsRecommendedWorkers(): bool
    {
        return ! $this->isVisaAttestation();
    }

    public function isChangePreWorker(): bool
    {
        return strtoupper($this->code) === 'CPA';
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(Token::class);
    }

    /** The category's document checklist, in the order the upload form shows it. */
    public function documentRequirements(): HasMany
    {
        return $this->hasMany(DocumentRequirement::class)->orderBy('display_order')->orderBy('id');
    }

    /** The token column holding this category's number of workers, or null when it has none. */
    public function workerQuantityField(): ?string
    {
        return match (true) {
            $this->isDemandLetterSubmission() => 'demanded_workers',
            $this->isVisaAttestation() => 'required_visa_attestation',
            $this->isChangePreWorker() => 'required_worker_changes',
            default => null,
        };
    }
}
