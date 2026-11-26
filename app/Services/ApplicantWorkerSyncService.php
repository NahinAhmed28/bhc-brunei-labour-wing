<?php

namespace App\Services;

use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerStatusHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Upserts Applicant Entry applicants into workers (one-way: Applicant Entry -> BHC Brunei).
 *
 * Rules (agreed mapping):
 * - Match by applicant_entry_id; otherwise adopt an unlinked worker with the same passport number.
 * - Applicant Entry owns: full_name, passport_number, phone, registration_number, registration_date,
 *   flight_date, ic_status, ic_received_date, insurance_status, insurance_date, tracking_status and the source_* columns.
 *   Empty source values never erase a value already present in BHC.
 * - Everything else (token once linked, visa/medical/BOESL status, family details, ...) belongs to BHC
 *   and is never overwritten. Workers are never deleted or restored by the sync.
 * - Two-way: fields edited in BHC and not yet confirmed by Applicant Entry (ApplicantEntryPushService)
 *   are not overwritten here — the BHC edit is on its way and wins (note: kept_pending_bhc_edit).
 *   Changes made by this sync are never sent back.
 * - Result reasons contain codes and IDs only, never personal data.
 */
class ApplicantWorkerSyncService
{
    public const SOURCE_STATUSES = ['pending', 'sent_to_bhc', 'registered', 'ic_received', 'insurance_received'];

    private const TRACKING_RANK = ['pending' => 0, 'in-progress' => 1, 'complete' => 2];

    private const HISTORY_FIELDS = ['tracking_status', 'ic_status', 'insurance_status'];

    private const EARLIEST_PLAUSIBLE_DATE = '2000-01-01';

    private const LATEST_PLAUSIBLE_DATE = '2100-12-31';

    public function __construct(private ApplicantTokenResolver $tokenResolver) {}

    /** @return array<string, mixed> */
    public static function itemRules(): array
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
            'applicant_name' => ['required', 'string', 'max:255'],
            'passport_no' => ['required', 'string', 'max:100'],
            'bhc_no' => ['nullable', 'string', 'max:255'],
            'agency_name' => ['nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'flight_date' => ['nullable', 'date_format:Y-m-d'],
            'phone_number' => ['nullable', 'string', 'max:50'],
            'registration_no' => ['nullable', 'string', 'max:100'],
            'registered_at' => ['nullable', 'date'],
            'ic_received_at' => ['nullable', 'date'],
            'insurance_received_at' => ['nullable', 'date'],
            'status' => ['nullable', 'string', 'in:'.implode(',', self::SOURCE_STATUSES)],
            'created_at' => ['nullable', 'date'],
        ];
    }

    public function syncUser(): User
    {
        return User::firstOrCreate(
            ['email' => config('services.applicant_entry.sync_user_email')],
            ['name' => 'Applicant Entry Sync (system)', 'password' => Hash::make(Str::random(64)), 'is_active' => false, 'role_id' => null],
        );
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array{results: list<array<string, mixed>>, summary: array<string, int>}
     */
    public function sync(array $items): array
    {
        $user = $this->syncUser();
        $results = [];
        foreach ($items as $index => $item) {
            $results[] = $this->syncOne(is_array($item) ? $item : [], $user, $index);
        }

        $summary = ['received' => count($results)];
        foreach (['created', 'updated', 'unchanged', 'skipped'] as $status) {
            $summary[$status] = count(array_filter($results, fn (array $result): bool => $result['status'] === $status));
        }

        return ['results' => $results, 'summary' => $summary];
    }

    /** @return array<string, mixed> */
    private function syncOne(array $item, User $user, int $index): array
    {
        $validator = Validator::make($item, self::itemRules());
        if ($validator->fails()) {
            return $this->result($item['id'] ?? null, 'skipped', reason: 'invalid_fields:'.implode(',', array_keys($validator->errors()->messages())), index: $index);
        }

        $data = $validator->validated();
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn (): array => $this->upsert($data, $user));
            } catch (UniqueConstraintViolationException $exception) {
                // Two requests raced to create the same worker: the second attempt finds and updates it.
                if ($attempt >= 2) {
                    return $this->result($data['id'], 'skipped', reason: 'duplicate_conflict');
                }
            } catch (Throwable $exception) {
                // Exception messages can contain SQL bindings (personal data): log only the class and the applicant ID.
                Log::warning('Applicant Entry sync failed for an applicant.', ['applicant_entry_id' => $data['id'], 'exception' => $exception::class]);

                return $this->result($data['id'], 'skipped', reason: 'server_error');
            }
        }
    }

    /** @return array<string, mixed> */
    private function upsert(array $data, User $user): array
    {
        $applicantId = (int) $data['id'];
        $passport = self::normalizePassport($data['passport_no']);

        $worker = Worker::withTrashed()->where('applicant_entry_id', $applicantId)->lockForUpdate()->first();
        $wasLinked = $worker !== null;

        if ($worker === null) {
            $worker = Worker::withTrashed()->where('passport_number', $passport)->lockForUpdate()->first();
            if ($worker?->applicant_entry_id !== null) {
                return $this->result($applicantId, 'skipped', reason: 'passport_linked_to_applicant:'.$worker->applicant_entry_id);
            }
        }

        if ($worker?->trashed()) {
            return $this->result($applicantId, 'skipped', $worker->id, reason: 'worker_deleted_in_bhc');
        }

        if ($worker !== null && strcasecmp($worker->passport_number, $passport) !== 0) {
            $holder = Worker::withTrashed()->where('passport_number', $passport)->whereKeyNot($worker->id)->first();
            if ($holder !== null) {
                return $this->result($applicantId, 'skipped', $worker->id, reason: 'passport_used_by_worker:'.$holder->id);
            }
        }

        $isNew = $worker === null;
        $before = $isNew ? [] : WorkerHistoryService::snapshot($worker);
        $worker ??= new Worker(['nationality' => 'Bangladeshi', 'created_by' => $user->id]);
        $notes = [];
        $old = $worker->only(self::HISTORY_FIELDS);

        $worker->applicant_entry_id = $applicantId;
        $worker->full_name = trim($data['applicant_name']);
        $worker->passport_number = $passport;
        // Stored without the date Applicant Entry appends ("071/26;03/02/2026" -> "071/26").
        $worker->source_bhc_no = BhcReferenceService::withoutDate($data['bhc_no'] ?? null);
        $worker->source_company_name = $data['company_name'] ?? null;
        $worker->source_agency_name = $data['agency_name'] ?? null;

        $this->fillIfPresent($worker, 'phone', $data['phone_number'] ?? null);
        $this->fillIfPresent($worker, 'registration_number', $data['registration_no'] ?? null);
        $this->fillIfPresent($worker, 'registration_date', self::dateOnly($data['registered_at'] ?? null));

        $flightDate = self::dateOnly($data['flight_date'] ?? null);
        if ($flightDate !== null && ($flightDate < self::EARLIEST_PLAUSIBLE_DATE || $flightDate > self::LATEST_PLAUSIBLE_DATE)) {
            $notes[] = 'flight_date_ignored';
            $flightDate = null;
        }
        $this->fillIfPresent($worker, 'flight_date', $flightDate);

        $icReceived = filled($data['ic_received_at'] ?? null);
        $insuranceReceived = filled($data['insurance_received_at'] ?? null);
        $isRegistered = filled($data['registered_at'] ?? null) || filled($data['registration_no'] ?? null)
            || in_array($data['status'] ?? null, ['registered', 'ic_received', 'insurance_received'], true);

        // Once a worker is linked, Applicant Entry may also move a status back (e.g. an IC tick removed).
        // When an existing BHC worker is first adopted, statuses only move forward.
        $this->applyReceivedStatus($worker, 'ic_status', $icReceived, $wasLinked);
        $this->applyReceivedStatus($worker, 'insurance_status', $insuranceReceived, $wasLinked);
        if ($insuranceReceived) {
            $worker->insurance_date = self::dateOnly($data['insurance_received_at']);
        } elseif ($wasLinked && $worker->insurance_status === 'pending' && $worker->isDirty('insurance_status')) {
            $worker->insurance_date = null;
        }
        if ($icReceived) {
            $worker->ic_received_date = self::dateOnly($data['ic_received_at']);
        } elseif ($wasLinked && $worker->ic_status === 'pending' && $worker->isDirty('ic_status')) {
            $worker->ic_received_date = null;
        }

        $tracking = $icReceived && $insuranceReceived ? 'complete' : ($isRegistered ? 'in-progress' : 'pending');
        $current = $worker->tracking_status ?? 'pending';
        if ($isNew || $wasLinked || (self::TRACKING_RANK[$tracking] ?? 0) > (self::TRACKING_RANK[$current] ?? 0)) {
            $worker->tracking_status = $tracking;
        }

        if ($worker->token_id === null) {
            $worker->token_id = $this->tokenResolver->resolve($data['bhc_no'] ?? null, $data['company_name'] ?? null);
        }

        // A BHC edit of these columns has not reached Applicant Entry yet: keep it instead of the older incoming value.
        $kept = false;
        $keepColumns = $isNew ? [] : ApplicantEntryPushService::pendingWorkerColumns($worker);
        if (array_intersect($keepColumns, ['registration_date', 'ic_status', 'insurance_status']) !== []) {
            $keepColumns[] = 'tracking_status'; // derived from those, so it stays with them
        }
        foreach ($keepColumns as $column) {
            if ($worker->isDirty($column)) {
                $worker->setAttribute($column, $worker->getRawOriginal($column));
                $kept = true;
            }
        }
        if ($kept) {
            $notes[] = 'kept_pending_bhc_edit';
        }

        if ($isNew && filled($data['created_at'] ?? null)) {
            $worker->created_at = CarbonImmutable::parse($data['created_at']);
        }

        $changed = array_keys($worker->getDirty());
        $worker->applicant_entry_synced_at = now();

        if (! $isNew && $changed === []) {
            // Record the sync time only; leave updated_at alone so the worker doesn't look edited.
            $worker->timestamps = false;
            $worker->saveQuietly();
            $worker->timestamps = true;

            return $this->result($applicantId, 'unchanged', $worker->id, $worker->token_id !== null, notes: $notes);
        }

        if (! $isNew) {
            $worker->updated_by = $user->id;
        }
        $worker->save();

        if (! $isNew) {
            foreach (self::HISTORY_FIELDS as $field) {
                if (($old[$field] ?? null) !== $worker->$field) {
                    WorkerStatusHistory::create(['worker_id' => $worker->id, 'field' => $field, 'previous_value' => $old[$field] ?? null, 'new_value' => $worker->$field, 'changed_by' => $user->id, 'remarks' => 'Applicant Entry sync']);
                }
            }
        }

        // Full old/new values go to the worker's own history; the audit entry hides personal fields.
        WorkerHistoryService::record($isNew ? 'sync-create' : 'sync-update', $worker, $before, $user->id, 'Applicant Entry sync (applicant #'.$applicantId.')');

        return $this->result($applicantId, $isNew ? 'created' : 'updated', $worker->id, $worker->token_id !== null, notes: $notes);
    }

    private function applyReceivedStatus(Worker $worker, string $field, bool $received, bool $wasLinked): void
    {
        if ($received) {
            $worker->$field = 'received';
        } elseif ($wasLinked && $worker->$field === 'received') {
            $worker->$field = 'pending';
        } elseif ($worker->$field === null) {
            $worker->$field = 'pending';
        }
    }

    private function fillIfPresent(Worker $worker, string $field, ?string $value): void
    {
        $value = $value === null ? null : trim($value);
        if ($value !== null && $value !== '') {
            $worker->$field = $value;
        }
    }

    private static function normalizePassport(string $passport): string
    {
        return strtoupper(preg_replace('/\s+/', '', $passport) ?? '');
    }

    private static function dateOnly(?string $value): ?string
    {
        return filled($value) ? CarbonImmutable::parse($value)->toDateString() : null;
    }

    /** @return array<string, mixed> */
    private function result(mixed $applicantId, string $status, ?int $workerId = null, bool $tokenLinked = false, ?string $reason = null, array $notes = [], ?int $index = null): array
    {
        return array_filter([
            'id' => is_numeric($applicantId) ? (int) $applicantId : null,
            'index' => $index,
            'status' => $status,
            'worker_id' => $workerId,
            'token_linked' => $status === 'skipped' ? null : $tokenLinked,
            'reason' => $reason,
            'notes' => $notes ?: null,
        ], fn ($value): bool => $value !== null);
    }
}
