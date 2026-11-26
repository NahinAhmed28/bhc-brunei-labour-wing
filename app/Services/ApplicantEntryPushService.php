<?php

namespace App\Services;

use App\Exceptions\ApplicantEntryPushException;
use App\Jobs\PushWorkersToApplicantEntry;
use App\Models\Worker;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BHC Brunei -> Applicant Entry: sends worker edits made here to the linked applicant
 * (ApplicantWorkerSyncService is the other direction).
 *
 * - Only workers linked to an applicant (applicant_entry_id) and only the Applicant Entry fields
 *   that a person changed here are sent. Changes that came from the sync itself are never sent back.
 * - The changed field names wait in workers.applicant_entry_push_fields until Applicant Entry confirms;
 *   values are read when sending, so the latest value always goes.
 * - Logs, stored errors and audit entries hold IDs, field names and codes only — never personal data.
 */
class ApplicantEntryPushService
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SYNCED = 'synced';

    public const STATUS_FAILED = 'failed';

    /** Applicant Entry field => the BHC worker columns it is built from. */
    public const FIELD_MAP = [
        'applicant_name' => ['full_name'],
        'passport_no' => ['passport_number'],
        'phone_number' => ['phone'],
        'registration_no' => ['registration_number'],
        'registered_at' => ['registration_date'],
        'flight_date' => ['flight_date'],
        'ic_received_at' => ['ic_status', 'ic_received_date'],
        'insurance_received_at' => ['insurance_status', 'insurance_date'],
    ];

    /** Applicant Entry fields affected by these changed worker columns. */
    public static function applicantFields(array $workerColumns): array
    {
        return array_keys(array_filter(self::FIELD_MAP, fn (array $columns): bool => array_intersect($columns, $workerColumns) !== []));
    }

    /** Worker columns that are waiting to be sent, so incoming Applicant Entry data must not overwrite them. */
    public static function pendingWorkerColumns(Worker $worker): array
    {
        $fields = (array) ($worker->applicant_entry_push_fields ?? []);

        return array_values(array_unique(array_merge([], ...array_map(fn (string $field): array => self::FIELD_MAP[$field] ?? [], $fields))));
    }

    /** Call after a person saved $worker: queues the changed Applicant Entry fields for sending. */
    public static function queueChanges(Worker $worker, array $changedColumns): void
    {
        if ($worker->applicant_entry_id === null) {
            return;
        }
        $fields = self::applicantFields($changedColumns);
        if ($fields === []) {
            return;
        }

        $current = json_decode((string) self::rows([$worker->id])->lockForUpdate()->value('applicant_entry_push_fields'), true) ?: [];
        $pending = array_values(array_unique([...$current, ...$fields]));
        self::rows([$worker->id])->update(['applicant_entry_push_fields' => json_encode($pending), 'applicant_entry_push_status' => self::STATUS_PENDING, 'applicant_entry_push_error' => null]);
        $worker->setRawAttributes(['applicant_entry_push_fields' => json_encode($pending), 'applicant_entry_push_status' => self::STATUS_PENDING] + $worker->getAttributes(), true);

        self::dispatch([$worker->id]);
    }

    /** Queue these workers (already marked pending) for sending, in chunks. */
    public static function dispatch(array $workerIds): void
    {
        if (! config('services.applicant_entry.push_enabled')) {
            return;
        }
        foreach (array_chunk(array_values(array_unique(array_map('intval', $workerIds))), max(1, (int) config('services.applicant_entry.push_chunk_size', 100))) as $chunk) {
            PushWorkersToApplicantEntry::dispatch($chunk)->onQueue(config('services.applicant_entry.push_queue', 'applicant-entry-push'));
        }
    }

    /**
     * Send these workers' pending fields now and record the outcome per worker.
     *
     * @param  list<int>  $workerIds
     * @return list<array<string, mixed>> Applicant Entry's per-applicant results
     *
     * @throws ApplicantEntryPushException when the whole request failed; ->retryable says whether trying again can help
     */
    public function send(array $workerIds): array
    {
        $workers = Worker::query()->whereKey($workerIds)->whereNotNull('applicant_entry_id')->whereNotNull('applicant_entry_push_fields')->get()
            ->filter(fn (Worker $worker): bool => (array) $worker->applicant_entry_push_fields !== []);
        if ($workers->isEmpty()) {
            return [];
        }

        $sentFields = $workers->mapWithKeys(fn (Worker $worker): array => [$worker->id => (array) $worker->applicant_entry_push_fields])->all();
        self::rows(array_keys($sentFields))->increment('applicant_entry_push_attempts');

        try {
            $response = $this->request($workers->map(fn (Worker $worker): array => self::payload($worker))->values()->all());
        } catch (ApplicantEntryPushException $exception) {
            $this->mark(array_keys($sentFields), $exception->retryable ? self::STATUS_PENDING : self::STATUS_FAILED, $exception->getMessage());
            Log::warning('Applicant Entry push request failed.', ['error' => $exception->getMessage(), 'workers' => count($sentFields), 'retryable' => $exception->retryable]);
            throw $exception;
        }

        $results = collect($response['results'] ?? [])->keyBy('applicant_id');
        foreach ($workers as $worker) {
            $result = $results->get($worker->applicant_entry_id);
            if ($result === null) {
                $this->mark([$worker->id], self::STATUS_FAILED, 'no_result_from_applicant_entry');
            } elseif (in_array($result['status'] ?? null, ['updated', 'unchanged'], true)) {
                $this->confirm($worker, $sentFields[$worker->id], $result);
            } else {
                // A data problem Applicant Entry reported for this worker; resending unchanged data will not help.
                $this->mark([$worker->id], self::STATUS_FAILED, 'applicant_entry_'.($result['status'] ?? 'unknown').':'.($result['reason'] ?? 'unknown'));
            }
        }

        return $results->values()->all();
    }

    /** Called when all automatic retries are used up. */
    public function markExhausted(array $workerIds, ?Throwable $exception): void
    {
        $error = $exception instanceof ApplicantEntryPushException ? $exception->getMessage() : 'job_failed:'.($exception ? class_basename($exception) : 'unknown');

        self::rows($workerIds)->where('applicant_entry_push_status', self::STATUS_PENDING)->update([
            'applicant_entry_push_status' => self::STATUS_FAILED,
            'applicant_entry_push_error' => mb_substr($error, 0, 500),
        ]);
    }

    /** @return array<string, mixed> */
    public static function payload(Worker $worker): array
    {
        $date = fn ($value): ?string => $value?->format('Y-m-d');
        $received = fn (string $status, $value): ?string => $worker->$status === 'received' ? ($date($value) ?? now()->toDateString()) : null;
        $values = [
            'applicant_name' => $worker->full_name,
            'passport_no' => $worker->passport_number,
            'phone_number' => $worker->phone,
            'registration_no' => $worker->registration_number,
            'registered_at' => $date($worker->registration_date),
            'flight_date' => $date($worker->flight_date),
            'ic_received_at' => $received('ic_status', $worker->ic_received_date),
            'insurance_received_at' => $received('insurance_status', $worker->insurance_date),
        ];

        return [
            'applicant_id' => $worker->applicant_entry_id,
            'worker_id' => $worker->id,
            'fields' => array_intersect_key($values, array_flip((array) $worker->applicant_entry_push_fields)),
        ];
    }

    /** Applicant Entry has the sent fields: clear them, keeping any field edited again while the request ran. */
    private function confirm(Worker $worker, array $sent, array $result): void
    {
        DB::transaction(function () use ($worker, $sent, $result) {
            $current = json_decode((string) self::rows([$worker->id])->lockForUpdate()->value('applicant_entry_push_fields'), true) ?: [];
            $remaining = array_values(array_diff($current, $sent));
            $notes = (array) ($result['notes'] ?? []);
            self::rows([$worker->id])->update([
                'applicant_entry_push_fields' => $remaining === [] ? null : json_encode($remaining),
                'applicant_entry_push_status' => $remaining === [] ? self::STATUS_SYNCED : self::STATUS_PENDING,
                'applicant_entry_push_error' => $notes === [] ? null : 'notes:'.implode(',', $notes),
                'applicant_entry_pushed_at' => now(),
            ]);
            if ($remaining !== []) {
                self::dispatch([$worker->id]);
            }
        });

        // Field names only; who made the edit is on the edit's own audit entry.
        AuditService::record('push-applicant-entry', 'workers', $worker, [], [], 'Sent to Applicant Entry (applicant #'.$worker->applicant_entry_id.'): '.implode(', ', $sent).' — '.($result['status'] ?? 'unknown'));
    }

    /** @return array<string, mixed> */
    private function request(array $payload): array
    {
        $url = (string) config('services.applicant_entry.push_url');
        $key = (string) config('services.applicant_entry.push_api_key');

        if ($url === '' || $key === '') {
            throw new ApplicantEntryPushException('not_configured', retryable: false);
        }
        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new ApplicantEntryPushException('url_must_be_https', retryable: false);
        }

        try {
            $response = Http::withHeaders(['X-Api-Key' => $key])
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout((int) config('services.applicant_entry.push_timeout', 30))
                ->post($url, ['workers' => $payload]);
        } catch (ConnectionException) {
            throw new ApplicantEntryPushException('applicant_entry_unreachable', retryable: true);
        }

        $status = $response->status();
        if ($response->successful() && is_array($response->json('results'))) {
            return $response->json();
        }

        // 429 / 5xx are temporary; 401 (wrong key), 403 (not HTTPS), 422 (bad payload) need fixing first.
        $retryable = $status === 429 || $status >= 500 || $response->successful();

        throw new ApplicantEntryPushException('http_'.$status.($response->successful() ? ':unexpected_body' : ''), retryable: $retryable);
    }

    /** Push bookkeeping is written without Eloquent, so it neither touches updated_at nor looks like an edit. */
    private static function rows(array $ids): Builder
    {
        return Worker::query()->whereKey($ids)->toBase();
    }

    private function mark(array $ids, string $status, string $error): void
    {
        self::rows($ids)->update(['applicant_entry_push_status' => $status, 'applicant_entry_push_error' => mb_substr($error, 0, 500)]);
    }
}
