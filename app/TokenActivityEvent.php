<?php

namespace App;

enum TokenActivityEvent: string
{
    case Submitted = 'submitted';
    case Received = 'received';
    case FeedbackSent = 'feedback-sent';
    case FieldsUpdated = 'fields-updated';
    case DocumentUploaded = 'document-uploaded';
    case Resubmitted = 'resubmitted';
    case FeedbackResolved = 'feedback-resolved';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Submitted',
            self::Received => 'Received',
            self::FeedbackSent => 'Sent back for update',
            self::FieldsUpdated => 'Demand information updated',
            self::DocumentUploaded => 'Document uploaded or replaced',
            self::Resubmitted => 'Resubmitted',
            self::FeedbackResolved => 'Feedback resolved',
            self::Approved => 'Approved by the High Commission',
            self::Rejected => 'Rejected by the High Commission',
        };
    }
}
