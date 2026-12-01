<?php

namespace App\Models;

use App\Services\WorkerHistoryService;
use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    protected $guarded = [];

    /** Bookkeeping keys left out of the audit trail's change list. */
    private const IGNORED_KEYS = ['id', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'applicant_entry_synced_at', 'applicant_entry_push_fields', 'applicant_entry_push_status', 'applicant_entry_push_error', 'applicant_entry_push_attempts', 'applicant_entry_pushed_at'];

    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array'];
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * What changed, for the audit trail page: [key => [old, new]].
     * Entries saved before field-level history held a full copy of the record, so only keys whose
     * value differs are listed. Worker personal fields are always shown as hidden.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public function changedValues(): array
    {
        $old = is_array($this->old_values) ? $this->old_values : [];
        $new = is_array($this->new_values) ? $this->new_values : [];
        $changes = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            if (in_array($key, self::IGNORED_KEYS, true)) {
                continue;
            }
            $before = $old[$key] ?? null;
            $after = $new[$key] ?? null;
            if ($old !== [] && $new !== [] && $before == $after) {
                continue;
            }
            if ($this->module === 'workers' && in_array($key, WorkerHistoryService::PERSONAL_FIELDS, true)) {
                $before = $before === null ? null : WorkerHistoryService::HIDDEN_VALUE;
                $after = $after === null ? null : WorkerHistoryService::HIDDEN_VALUE;
            }
            $changes[$key] = [$before, $after];
        }

        return $changes;
    }

    /** The worker this entry is about, for linking to its view page. */
    public function workerId(): ?int
    {
        if ($this->record_type === Worker::class && is_numeric($this->record_id)) {
            return (int) $this->record_id;
        }
        $workerId = $this->new_values['worker_id'] ?? $this->old_values['worker_id'] ?? null;

        return $this->module === 'documents' && is_numeric($workerId) ? (int) $workerId : null;
    }
}
