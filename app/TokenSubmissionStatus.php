<?php

namespace App;

/** Where a token is in the agency and company application journey (see Token::submissionStatus()). */
enum TokenSubmissionStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case ReturnedForCorrection = 'returned-for-correction';
    case Resubmitted = 'resubmitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Submitted => 'Submitted',
            self::ReturnedForCorrection => 'Returned for correction',
            self::Resubmitted => 'Resubmitted',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Approved => 'status-success',
            self::Rejected, self::Cancelled => 'status-danger',
            self::ReturnedForCorrection, self::Draft => 'status-warning',
            self::Submitted, self::Resubmitted => 'status-info',
        };
    }
}
