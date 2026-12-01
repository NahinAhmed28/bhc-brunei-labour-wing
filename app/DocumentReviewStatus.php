<?php

namespace App;

/** The High Commission's check of one required document, its physical original, or the payment. */
enum DocumentReviewStatus: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Missing = 'missing';
    case Invalid = 'invalid';
    case NotApplicable = 'not-applicable';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Verified => 'Verified',
            self::Missing => 'Missing',
            self::Invalid => 'Invalid',
            self::NotApplicable => 'Not applicable',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Verified => 'status-success',
            self::Missing, self::Invalid => 'status-danger',
            self::NotApplicable => 'status-info',
            self::Pending => 'status-warning',
        };
    }

    /** Missing and invalid documents are the ones the agency or company must replace when the token is returned. */
    public function needsCorrection(): bool
    {
        return $this === self::Missing || $this === self::Invalid;
    }

    /** Verified and not-applicable documents do not hold up approval. */
    public function isSettled(): bool
    {
        return $this === self::Verified || $this === self::NotApplicable;
    }
}
