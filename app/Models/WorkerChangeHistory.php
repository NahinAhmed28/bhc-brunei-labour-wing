<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One changed field of a worker: who, when, which field, old and new value (see WorkerHistoryService). */
class WorkerChangeHistory extends Model
{
    protected $guarded = [];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function auditLog()
    {
        return $this->belongsTo(AuditLog::class);
    }
}
