<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Token;
use App\Models\Worker;
use App\Models\WorkerChangeHistory;
use DateTimeInterface;

/**
 * Field-level worker history.
 *
 * - worker_change_histories keeps the full old and new value of every changed field. It is shown
 *   only on the worker view page, to the same people who can already see the worker.
 * - audit_logs gets one entry per save with the changed field names. Values of personal fields
 *   (names, passport, contact, addresses) are replaced with a placeholder there, so the audit
 *   trail never holds full personal details.
 */
class WorkerHistoryService
{
    public const HIDDEN_VALUE = '[personal data]';

    /** Never written to the audit trail; the full values stay in the worker's own history. */
    public const PERSONAL_FIELDS = [
        'full_name', 'passport_number', 'phone', 'email', 'father_name', 'mother_name', 'date_of_birth',
        'national_id', 'permanent_address', 'present_address', 'passport_issue_date', 'passport_expiry_date',
        'passport_authority', 'source_agency_name', 'source_company_name',
    ];

    /** Bookkeeping columns, not edits. */
    private const IGNORED_FIELDS = ['id', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'applicant_entry_synced_at', 'applicant_entry_push_fields', 'applicant_entry_push_status', 'applicant_entry_push_error', 'applicant_entry_push_attempts', 'applicant_entry_pushed_at'];

    public const FIELD_LABELS = [
        'token_id' => 'Token',
        'full_name' => 'Applicant Name',
        'passport_number' => 'Passport No.',
        'flight_date' => 'Flight Date',
        'phone' => 'Phone Number',
        'email' => 'Email',
        'registration_number' => 'Registration No.',
        'registration_date' => 'Registration Date',
        'ic_status' => 'IC Card Status',
        'ic_received_date' => 'IC Received Date',
        'insurance_status' => 'Insurance Status',
        'insurance_date' => 'Insurance Received Date',
        'tracking_status' => 'Tracking Status',
        'visa_status' => 'Visa Status',
        'flight_status' => 'Flight Status',
        'medical_status' => 'Medical Status',
        'boesl_status' => 'BOESL Status',
        'remarks' => 'Remarks',
        'father_name' => "Father's Name",
        'mother_name' => "Mother's Name",
        'date_of_birth' => 'Date of Birth',
        'gender' => 'Gender',
        'marital_status' => 'Marital Status',
        'nationality' => 'Nationality',
        'national_id' => 'National ID',
        'permanent_address' => 'Permanent Address',
        'present_address' => 'Present Address',
        'passport_issue_date' => 'Passport Issue Date',
        'passport_expiry_date' => 'Passport Expiry Date',
        'passport_authority' => 'Issuing Authority',
        'job_category' => 'Job Category',
        'salary' => 'Salary',
        'contract_duration' => 'Contract Duration',
        'demand_reference' => 'Demand Reference',
        'worker_type' => 'Worker Type',
        'pre_selected' => 'Pre-selected',
        'applicant_entry_id' => 'Applicant Entry ID',
        'source_bhc_no' => 'BHC No. (Applicant Entry)',
        'source_agency_name' => 'Agency Name (Applicant Entry)',
        'source_company_name' => 'Company Name (Applicant Entry)',
        'record' => 'Worker record',
    ];

    public const ACTION_LABELS = [
        'create' => 'Created',
        'update' => 'Edited',
        'mark-registered' => 'Marked registered',
        'sync-create' => 'Created by Applicant Entry sync',
        'sync-update' => 'Updated by Applicant Entry sync',
        'upload-document' => 'Document uploaded',
        'replace-document' => 'Document replaced',
        'remove-document' => 'Document removed',
        'bhc-cleanup' => 'BHC No. cleaned up',
    ];

    /**
     * Comparable values of every editable column, taken before a change.
     *
     * @return array<string, string|null>
     */
    public static function snapshot(Worker $worker): array
    {
        $values = [];
        foreach (array_keys($worker->getAttributes()) as $field) {
            if (! in_array($field, self::IGNORED_FIELDS, true)) {
                $values[$field] = self::normalize($worker->getAttribute($field));
            }
        }

        return $values;
    }

    /**
     * Compare $before with the saved worker and record what changed: field rows plus one audit entry.
     * Returns the audit entry, or null when nothing changed.
     *
     * @param  array<string, string|null>  $before  snapshot() taken before the change; [] for a new worker
     */
    public static function record(string $action, Worker $worker, array $before, ?int $userId = null, ?string $reason = null): ?AuditLog
    {
        $after = self::snapshot($worker);
        $isNew = $before === [];
        $changes = [];
        foreach ($after as $field => $value) {
            $old = $before[$field] ?? null;
            if ($old !== $value && ! ($isNew && $value === null)) {
                $changes[$field] = [$old, $value];
            }
        }

        if ($changes === [] && ! $isNew) {
            return null;
        }

        $mask = fn (string $field, ?string $value): ?string => $value !== null && in_array($field, self::PERSONAL_FIELDS, true) ? self::HIDDEN_VALUE : $value;
        $audit = AuditService::record(
            $action,
            'workers',
            $worker,
            $isNew ? [] : array_map(fn ($field) => $mask($field, $changes[$field][0]), array_combine(array_keys($changes), array_keys($changes))),
            array_map(fn ($field) => $mask($field, $changes[$field][1]), array_combine(array_keys($changes), array_keys($changes))),
            $reason,
            $userId,
        );

        $userId ??= auth()->id();
        if ($isNew) {
            // A new worker gets a single "created" row; its starting values are the view page itself.
            self::insertRows($worker, $audit, $userId, $action, ['record' => [null, 'created']]);
        } else {
            self::insertRows($worker, $audit, $userId, $action, $changes);
        }

        return $audit;
    }

    /** A document upload, replacement or removal, as a "Document: <type>" row on the worker's history. */
    public static function recordDocument(Worker $worker, AuditLog $audit, string $action, string $type, ?string $old, ?string $new): void
    {
        self::insertRows($worker, $audit, auth()->id(), $action, ['document:'.$type => [$old, $new]]);
    }

    public static function fieldLabel(string $field): string
    {
        if (str_starts_with($field, 'document:')) {
            $type = substr($field, 9);

            return 'Document: '.(Worker::DOCUMENT_TYPES[$type] ?? ucwords(str_replace('-', ' ', $type)));
        }

        return self::FIELD_LABELS[$field] ?? ucwords(str_replace('_', ' ', $field));
    }

    /** Human-readable value for the history list and the audit trail. */
    public static function displayValue(string $field, ?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if ($value === self::HIDDEN_VALUE) {
            return 'hidden (personal data)';
        }
        if ($field === 'token_id') {
            return Token::query()->whereKey($value)->value('token_number') ?? '#'.$value;
        }
        if ($field === 'pre_selected') {
            return $value === '1' ? 'Yes' : 'No';
        }
        if (array_key_exists($field, Worker::STATUS_OPTIONS)) {
            return Worker::optionLabel($value);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return date('d M Y', strtotime($value));
        }

        return $value;
    }

    private static function normalize(mixed $value): ?string
    {
        return match (true) {
            $value === null, $value === '' => null,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? '1' : '0',
            default => (string) $value,
        };
    }

    /** @param  array<string, array{0: string|null, 1: string|null}>  $changes */
    private static function insertRows(Worker $worker, AuditLog $audit, ?int $userId, string $action, array $changes): void
    {
        $now = now();
        $rows = [];
        foreach ($changes as $field => [$old, $new]) {
            $rows[] = ['worker_id' => $worker->id, 'audit_log_id' => $audit->id, 'user_id' => $userId, 'action' => $action, 'field' => $field, 'old_value' => $old, 'new_value' => $new, 'created_at' => $now, 'updated_at' => $now];
        }
        WorkerChangeHistory::insert($rows);
    }
}
