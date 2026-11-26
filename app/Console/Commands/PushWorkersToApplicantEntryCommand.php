<?php

namespace App\Console\Commands;

use App\Exceptions\ApplicantEntryPushException;
use App\Models\Worker;
use App\Services\ApplicantEntryPushService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Send worker edits waiting for Applicant Entry: retry failed ones (--failed) or pick up anything left
 * pending (--pending). Output shows worker / applicant IDs and reason codes only.
 */
class PushWorkersToApplicantEntryCommand extends Command
{
    protected $signature = 'workers:applicant-entry-push
        {--failed : Workers whose push failed}
        {--pending : Workers still waiting to be sent}
        {--id=* : Specific worker IDs}
        {--older-than= : With --pending: only those not touched for this many minutes}
        {--now : Send immediately in this process and print a report, instead of queueing}';

    protected $description = 'Send worker edits made in BHC Brunei to Applicant Entry (queue them, or send now with a report)';

    public function handle(ApplicantEntryPushService $push): int
    {
        $query = $this->selection();
        if ($query === null) {
            $this->error('Choose what to send: --failed, --pending or --id=...');

            return self::INVALID;
        }

        $ids = $query->whereNotNull('applicant_entry_id')->whereNotNull('applicant_entry_push_fields')->orderBy('id')->pluck('id')->all();
        $this->info(count($ids).' worker(s) selected.');
        if ($ids === []) {
            return self::SUCCESS;
        }

        if (! $this->option('now')) {
            if (! config('services.applicant_entry.push_enabled')) {
                $this->warn('APPLICANT_ENTRY_PUSH_ENABLED is false: nothing is queued.');

                return self::SUCCESS;
            }
            Worker::query()->whereKey($ids)->toBase()->update(['applicant_entry_push_status' => ApplicantEntryPushService::STATUS_PENDING]);
            ApplicantEntryPushService::dispatch($ids);
            $this->info('Queued.');

            return self::SUCCESS;
        }

        $rows = [];
        $failed = false;
        foreach (array_chunk($ids, max(1, (int) config('services.applicant_entry.push_chunk_size', 100))) as $chunk) {
            try {
                foreach ($push->send($chunk) as $result) {
                    $rows[] = [$result['applicant_id'] ?? '?', $result['status'] ?? '?', $result['reason'] ?? implode(',', (array) ($result['notes'] ?? []))];
                    $failed = $failed || ($result['status'] ?? null) === 'skipped';
                }
            } catch (ApplicantEntryPushException $exception) {
                $this->error('Request failed: '.$exception->getMessage());

                return self::FAILURE;
            }
        }
        $this->table(['Applicant ID', 'Result', 'Reason / notes'], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function selection(): ?Builder
    {
        $query = Worker::query();

        return match (true) {
            (bool) $this->option('failed') => $query->where('applicant_entry_push_status', ApplicantEntryPushService::STATUS_FAILED),
            (bool) $this->option('pending') => $query->where('applicant_entry_push_status', ApplicantEntryPushService::STATUS_PENDING)
                ->when($this->option('older-than'), fn (Builder $q, $minutes) => $q->where('updated_at', '<', now()->subMinutes((int) $minutes))),
            $this->option('id') !== [] => $query->whereKey(array_map('intval', $this->option('id'))),
            default => null,
        };
    }
}
