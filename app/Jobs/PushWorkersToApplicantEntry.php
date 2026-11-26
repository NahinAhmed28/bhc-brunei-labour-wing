<?php

namespace App\Jobs;

use App\Exceptions\ApplicantEntryPushException;
use App\Services\ApplicantEntryPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one chunk of edited workers to Applicant Entry in the background.
 * If Applicant Entry is unreachable it retries with growing delays (about 6 hours in total), then marks them "failed".
 */
class PushWorkersToApplicantEntry implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public int $timeout = 90;

    /** @param  list<int>  $workerIds */
    public function __construct(public array $workerIds)
    {
        // Workers edited inside a DB transaction are only sent once it commits.
        $this->afterCommit();
    }

    /** Seconds to wait before retry 1, 2, 3, ... */
    public function backoff(): array
    {
        return [60, 300, 900, 1800, 3600, 7200, 7200];
    }

    public function handle(ApplicantEntryPushService $push): void
    {
        try {
            $push->send($this->workerIds);
        } catch (ApplicantEntryPushException $exception) {
            if (! $exception->retryable) {
                $this->fail($exception);

                return;
            }

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(ApplicantEntryPushService::class)->markExhausted($this->workerIds, $exception);
    }
}
