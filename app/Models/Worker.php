<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Worker extends Model
{
    use SoftDeletes;

    /** Dropdown options shared by the edit form, the view page and validation. */
    public const STATUS_OPTIONS = [
        'tracking_status' => ['pending', 'in-progress', 'complete'],
        'visa_status' => ['pending', 'processing', 'received', 'rejected'],
        'flight_status' => ['pending', 'booked', 'departed', 'cancelled'],
        'insurance_status' => ['pending', 'received', 'not-required'],
        'ic_status' => ['pending', 'received', 'not-required'],
        'medical_status' => ['pending', 'cleared', 'failed'],
        'boesl_status' => ['pending', 'submitted', 'returned', 'not-required'],
    ];

    public const GENDER_OPTIONS = ['Male', 'Female', 'Other'];

    public const MARITAL_STATUS_OPTIONS = ['Single', 'Married', 'Divorced', 'Widowed'];

    /** Same types, file types and size limit as before; kept in one place for the form and the controller. */
    public const DOCUMENT_TYPES = [
        'passport' => 'Passport copy',
        'photo' => 'Photo',
        'demand-letter' => 'Demand letter',
        'visa' => 'Visa document',
        'contract' => 'Employment contract',
        'medical' => 'Medical certificate',
        'insurance' => 'Insurance document',
        'flight-ticket' => 'Flight ticket',
        'other' => 'Other supporting document',
    ];

    public const DOCUMENT_MIMES = 'pdf,jpg,jpeg,png';

    public const DOCUMENT_MAX_KB = 10240;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date', 'passport_issue_date' => 'date', 'passport_expiry_date' => 'date', 'registration_date' => 'date', 'flight_date' => 'date', 'insurance_date' => 'date', 'ic_received_date' => 'date', 'pre_selected' => 'boolean', 'salary' => 'decimal:2', 'applicant_entry_synced_at' => 'datetime', 'applicant_entry_push_fields' => 'array', 'applicant_entry_pushed_at' => 'datetime'];
    }

    public static function optionLabel(?string $value): string
    {
        return $value === null || $value === '' ? '—' : ucwords(str_replace(['-', '_'], ' ', $value));
    }

    public function token()
    {
        return $this->belongsTo(Token::class);
    }

    public function statusHistories()
    {
        return $this->hasMany(WorkerStatusHistory::class)->latest();
    }

    public function changeHistories()
    {
        return $this->hasMany(WorkerChangeHistory::class)->latest('id');
    }

    public function documents()
    {
        return $this->hasMany(Document::class);
    }
}
