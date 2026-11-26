<?php

namespace App\Http\Requests;

use App\Models\Worker;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WorkerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasAnyRole('super-admin', 'administrator', 'data-entry') ?? false;
    }

    protected function prepareForValidation(): void
    {
        // Same normalisation the Applicant Entry sync applies, so passports stay comparable.
        if (is_string($this->passport_number)) {
            $this->merge(['passport_number' => strtoupper(preg_replace('/\s+/', '', $this->passport_number) ?? '')]);
        }
    }

    public function rules(): array
    {
        $id = $this->route('worker')?->id;
        $status = fn (string $field): array => ['required', Rule::in(Worker::STATUS_OPTIONS[$field])];

        return [
            // Applicant Info
            'token_id' => [$this->route('worker')?->token_id === null && $id !== null ? 'nullable' : 'required', 'exists:tokens,id'],
            'full_name' => 'required|string|max:255',
            'passport_number' => 'required|string|max:100|unique:workers,passport_number,'.$id.',id,deleted_at,NULL',
            'flight_date' => 'nullable|date',
            // Update Details
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'registration_number' => 'nullable|string|max:100',
            'registration_date' => 'nullable|date',
            // Update Tracking Status
            'ic_status' => $status('ic_status'),
            'ic_received_date' => 'nullable|date',
            'insurance_status' => $status('insurance_status'),
            'insurance_date' => 'nullable|date',
            'tracking_status' => $status('tracking_status'),
            'visa_status' => $status('visa_status'),
            'flight_status' => $status('flight_status'),
            'medical_status' => $status('medical_status'),
            'boesl_status' => $status('boesl_status'),
            'remarks' => 'nullable|string|max:5000',
            // Personal/passport and employment details are not edited for workers (columns kept, values untouched).
            'override_limit' => 'nullable|boolean',
            'override_reason' => 'nullable|required_if:override_limit,1|max:1000',
        ];
    }

    public function attributes(): array
    {
        return [
            'token_id' => 'token',
            'full_name' => 'applicant name',
            'passport_number' => 'passport number',
            'phone' => 'phone number',
            'registration_number' => 'registration number',
            'ic_status' => 'IC card status',
            'ic_received_date' => 'IC received date',
            'insurance_date' => 'insurance received date',
            'boesl_status' => 'BOESL status',
        ];
    }

    public function messages(): array
    {
        return ['passport_number.unique' => 'Another worker already has this passport number.'];
    }
}
