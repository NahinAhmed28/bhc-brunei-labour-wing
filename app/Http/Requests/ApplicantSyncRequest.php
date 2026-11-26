<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Accepts either one applicant object or {"applicants": [ ... ]}.
 * Structure is validated here; each applicant's fields are validated individually by
 * ApplicantWorkerSyncService so one bad row is reported without rejecting the rest of the chunk.
 */
class ApplicantSyncRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Authenticated by EnsureApplicantEntryApiKey.
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('applicants') && $this->has('id')) {
            $this->replace(['applicants' => [$this->all()]]);
        }
    }

    public function rules(): array
    {
        return [
            'applicants' => ['required', 'array', 'list', 'min:1', 'max:'.config('services.applicant_entry.max_batch', 500)],
            'applicants.*' => ['array'],
        ];
    }

    /** @return array<int, mixed> */
    public function applicants(): array
    {
        return $this->validated('applicants');
    }
}
