<?php

namespace App\Http\Requests;

use App\Models\Token;
use App\Models\TokenCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

class PortalTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()?->isPortalUser()) {
            return false;
        }

        $token = $this->route('token');

        return $token instanceof Token
            ? $this->user()->can('update', $token)
            : $this->user()->can('create', Token::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $category = TokenCategory::find($this->integer('token_category_id'));
        $isDemand = $category?->isDemandLetterSubmission() ?? false;
        $isVisa = $category?->isVisaAttestation() ?? false;
        $isWorkerChange = $category?->isChangePreWorker() ?? false;
        $isUpdate = $this->route('token') instanceof Token;

        return [
            'company_id' => [Rule::excludeIf($isUpdate || $this->user()->isCompany()), 'required', Rule::exists('companies', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'agency_id' => [Rule::excludeIf($isUpdate || $this->user()->isAgency()), 'required', Rule::exists('agencies', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'token_category_id' => ['required', Rule::exists('token_categories', 'id')->where('is_active', true)],
            'demanded_workers' => [Rule::excludeUnless($isDemand), Rule::requiredIf($isDemand), 'integer', 'min:1', 'max:10000'],
            'required_visa_attestation' => [Rule::excludeUnless($isVisa), Rule::requiredIf($isVisa), 'integer', 'min:1', 'max:10000'],
            'required_worker_changes' => [Rule::excludeUnless($isWorkerChange), Rule::requiredIf($isWorkerChange), 'integer', 'min:1', 'max:10000'],
            'pre_selected' => [Rule::excludeUnless($isDemand), 'nullable', 'boolean'],
            'demand_letter' => $isUpdate
                ? ['prohibited']
                : ['nullable', File::types(['pdf'])->extensions(['pdf'])->max(10 * 1024)],
            'portal_notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['portal_notes' => 'note / description'];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'demand_letter.mimes' => 'The demand letter must be a PDF.',
            'demand_letter.extensions' => 'The demand letter must have a PDF extension.',
            'demand_letter.max' => 'The demand letter may not be larger than 10 MB.',
            'demand_letter.prohibited' => 'Upload a new document version from the token page.',
        ];
    }
}
