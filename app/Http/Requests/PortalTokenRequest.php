<?php

namespace App\Http\Requests;

use App\Models\DocumentRequirement;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Services\TokenChecklistService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * The portal token form: a new application or draft, or a returned token being corrected. It checks
 * the format of what was sent; whether every required document is there is checked when submitting
 * (TokenChecklistService::missingForSubmission()), after the files are safely saved on the draft.
 */
class PortalTokenRequest extends FormRequest
{
    /** Buttons on a new application or a draft. */
    public const DRAFT_ACTIONS = ['draft', 'submit'];

    /** Buttons on a token the High Commission returned for correction. */
    public const CORRECTION_ACTIONS = ['save', 'resubmit'];

    private ?TokenCategory $category = null;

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
        $category = $this->selectedCategory();
        $isDemand = $category?->isDemandLetterSubmission() ?? false;
        $isVisa = $category?->isVisaAttestation() ?? false;
        $isWorkerChange = $category?->isChangePreWorker() ?? false;
        $isUpdate = $this->token() !== null;
        $needsQuantity = $this->portalAction() !== 'draft';

        return [
            'action' => ['nullable', Rule::in($this->isCorrection() ? self::CORRECTION_ACTIONS : self::DRAFT_ACTIONS)],
            'company_id' => [Rule::excludeIf($isUpdate || $this->user()->isCompany()), 'required', Rule::exists('companies', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'agency_id' => [Rule::excludeIf($isUpdate || $this->user()->isAgency()), 'required', Rule::exists('agencies', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'token_category_id' => [Rule::excludeIf($this->isCorrection()), 'required', Rule::exists('token_categories', 'id')->where('is_active', true)],
            'demanded_workers' => [Rule::excludeUnless($isDemand), Rule::requiredIf($isDemand && $needsQuantity), 'nullable', 'integer', 'min:1', 'max:10000'],
            'required_visa_attestation' => [Rule::excludeUnless($isVisa), Rule::requiredIf($isVisa && $needsQuantity), 'nullable', 'integer', 'min:1', 'max:10000'],
            'required_worker_changes' => [Rule::excludeUnless($isWorkerChange), Rule::requiredIf($isWorkerChange && $needsQuantity), 'nullable', 'integer', 'min:1', 'max:10000'],
            'pre_selected' => [Rule::excludeUnless($isDemand), 'nullable', 'boolean'],
            'demand_letter' => $this->acceptsDemandLetter()
                ? ['nullable', File::types(['pdf'])->extensions(['pdf'])->max(10 * 1024)]
                : ['prohibited'],
            'portal_notes' => ['nullable', 'string', 'max:5000'],
            'remove_documents' => ['nullable', 'array'],
            'remove_documents.*' => ['integer'],
        ] + $this->checklistRules();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        $attributes = ['portal_notes' => 'note / description'];
        foreach ($this->checklistRequirements() as $requirement) {
            $attributes['documents.'.$requirement->id] = $requirement->name;
            $attributes['documents.'.$requirement->id.'.*'] = $requirement->name;
            $attributes['attested_documents.'.$requirement->id] = $requirement->name;
        }

        return $attributes;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $messages = [
            'demand_letter.mimes' => 'The demand letter must be a PDF.',
            'demand_letter.extensions' => 'The demand letter must have a PDF extension.',
            'demand_letter.max' => 'The demand letter may not be larger than 10 MB.',
            'demand_letter.prohibited' => 'Upload a new document version from the token page.',
        ];
        foreach ($this->checklistRequirements() as $requirement) {
            $key = 'documents.'.$requirement->id.($requirement->allows_multiple_files ? '.*' : '');
            $messages[$key.'.file'] = $requirement->name.': upload PDF files only.';
            $messages[$key.'.mimes'] = $requirement->name.': upload PDF files only.';
            $messages[$key.'.extensions'] = $requirement->name.': upload PDF files only.';
            $messages[$key.'.max'] = $requirement->name.': each file may not be larger than '.$requirement->max_file_size_mb.' MB.';
            $messages[$key.'.uploaded'] = $requirement->name.': a file could not be uploaded. It may be larger than '.$requirement->max_file_size_mb.' MB.';
            $messages['attested_documents.'.$requirement->id.'.in'] = $requirement->name.': choose one of your attested demand letters for this company.';
            $messages['attested_documents.'.$requirement->id.'.prohibits'] = $requirement->name.': choose an attested demand letter or upload a copy, not both.';
        }

        return $messages;
    }

    /** The button pressed, defaulting to submit for a new application, save for a draft and save for a correction. */
    public function portalAction(): string
    {
        $allowed = $this->isCorrection() ? self::CORRECTION_ACTIONS : self::DRAFT_ACTIONS;
        $action = $this->input('action');

        return is_string($action) && in_array($action, $allowed, true)
            ? $action
            : ($this->isCorrection() ? 'save' : ($this->token() === null ? 'submit' : 'draft'));
    }

    /** Whether the user asked to send the application (or its corrections) to the High Commission. */
    public function wantsToSubmit(): bool
    {
        return in_array($this->portalAction(), ['submit', 'resubmit'], true);
    }

    /**
     * Active documents of the chosen category (of the token itself once it is submitted).
     *
     * @return Collection<int, DocumentRequirement>
     */
    public function checklistRequirements(): Collection
    {
        return $this->selectedCategory()?->documentRequirements->where('is_active', true)->values() ?? collect();
    }

    /** @return array<string, mixed> */
    private function checklistRules(): array
    {
        $rules = [];
        foreach ($this->checklistRequirements() as $requirement) {
            $file = File::types(['pdf'])->extensions(['pdf'])->max($requirement->maxFileSizeKilobytes());
            if ($requirement->allows_multiple_files) {
                $rules['documents.'.$requirement->id] = ['nullable', 'array'];
                $rules['documents.'.$requirement->id.'.*'] = [$file];
            } else {
                $rules['documents.'.$requirement->id] = ['nullable', $file];
            }
            if ($requirement->accepts_attested_demand_letter) {
                $rules['attested_documents.'.$requirement->id] = ['nullable', 'integer', Rule::in($this->attestedLetterIds()), 'prohibits:documents.'.$requirement->id];
                $rules['attested_source.'.$requirement->id] = ['nullable', Rule::in(['portal', 'upload'])];
            }
        }

        return $rules;
    }

    /** @return list<int> Attested demand letters the user may choose for this token's company. */
    private function attestedLetterIds(): array
    {
        $companyId = $this->token()?->company_id
            ?? ($this->user()->isCompany() ? $this->user()->company_id : $this->integer('company_id'));

        return TokenChecklistService::attestedDemandLetters($this->user(), (int) $companyId)->pluck('id')->all();
    }

    /** The optional demand letter is part of a new application, and of a draft that does not have one yet. */
    private function acceptsDemandLetter(): bool
    {
        $token = $this->token();

        return $token === null || ($token->is_draft
            && ! $token->documents()->whereNull('worker_id')->where('type', 'demand-letter')->exists());
    }

    private function selectedCategory(): ?TokenCategory
    {
        $categoryId = $this->isCorrection() ? $this->token()->token_category_id : $this->integer('token_category_id');

        if ($this->category?->id !== $categoryId) {
            $this->category = TokenCategory::with('documentRequirements')->find($categoryId);
        }

        return $this->category;
    }

    private function token(): ?Token
    {
        $token = $this->route('token');

        return $token instanceof Token ? $token : null;
    }

    /** A submitted token is only open to correction after the High Commission returns it. */
    private function isCorrection(): bool
    {
        return $this->token() !== null && ! $this->token()->is_draft;
    }
}
