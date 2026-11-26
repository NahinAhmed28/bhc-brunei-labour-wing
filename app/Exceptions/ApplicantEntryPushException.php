<?php

namespace App\Exceptions;

use RuntimeException;

/** A request to Applicant Entry failed. The message is an error code without personal data. */
class ApplicantEntryPushException extends RuntimeException
{
    public function __construct(string $code, public readonly bool $retryable)
    {
        parent::__construct($code);
    }
}
