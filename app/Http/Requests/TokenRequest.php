<?php

namespace App\Http\Requests;

use App\Models\TokenCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasAnyRole('super-admin', 'administrator') ?? false;
    }

    public function rules(): array
    {
        $category = TokenCategory::find($this->integer('token_category_id'));
        $isDemandLetterSubmission = $category?->isDemandLetterSubmission() ?? false;
        $isVisaAttestation = $category?->isVisaAttestation() ?? false;
        $isChangePreWorker = $category?->isChangePreWorker() ?? false;

        return [
            'token_number' => 'nullable|string|max:255',
            'company_id' => 'required|exists:companies,id',
            'agency_id' => 'required|exists:agencies,id',
            'token_category_id' => 'required|exists:token_categories,id',
            'current_holder_id' => ['nullable', Rule::exists('users', 'id')->where('is_active', true)],
            // Agent / Representative is no longer used for tokens (column kept, value untouched).
            'received_on' => 'required|date',
            'demanded_workers' => [
                Rule::excludeUnless($isDemandLetterSubmission),
                Rule::requiredIf($isDemandLetterSubmission),
                'integer',
                'min:1',
                'max:10000',
            ],
            'required_visa_attestation' => [
                Rule::excludeUnless($isVisaAttestation),
                Rule::requiredIf($isVisaAttestation),
                'integer',
                'min:1',
                'max:10000',
            ],
            'required_worker_changes' => [
                Rule::excludeUnless($isChangePreWorker),
                Rule::requiredIf($isChangePreWorker),
                'integer',
                'min:1',
                'max:10000',
            ],
            'approved_workers' => 'nullable|integer|min:0|max:10000',
            'pre_selected' => [Rule::excludeUnless($isDemandLetterSubmission), 'nullable', 'boolean'],
            'bhc_number' => 'nullable|max:100',
            'boesl_status' => ['required', Rule::in(\App\Models\Token::BOESL_STATUSES)],
            'boesl_date' => 'nullable|date',
            'site_visit_required' => 'nullable|boolean',
            'site_visit_date' => 'nullable|date',
            'site_visit_by' => 'nullable|max:255',
            'visa_status' => 'nullable|in:pending,processing,received,rejected',
            'file_status' => ['nullable', Rule::in(\App\Models\Token::TOKEN_STATUSES)],
            // A note is required when the token status is changed to rejected or returned.
            'status_note' => [
                Rule::requiredIf(fn (): bool => in_array($this->input('file_status'), \App\Models\Token::TOKEN_STATUSES_NEEDING_NOTE, true)
                    && $this->input('file_status') !== $this->route('token')?->file_status),
                'nullable', 'string', 'max:2000',
            ],
            'remarks' => 'nullable|max:5000',
            'change_reason' => 'nullable|max:1000',
        ];
    }

    public function messages(): array
    {
        return ['status_note.required' => 'Add a note saying why the token is rejected or returned.'];
    }
}
