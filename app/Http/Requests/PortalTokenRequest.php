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
 * Checklist inputs are keyed by row key (TokenChecklistService::rowKey()): the requirement id, or
 * "{id}-{slot}" for a recommended worker's copy of a per-worker section.
 */
class PortalTokenRequest extends FormRequest
{
    /** Buttons on a new application or a draft. */
    public const DRAFT_ACTIONS = ['draft', 'submit'];

    /** Buttons on a token the High Commission returned for correction. */
    public const CORRECTION_ACTIONS = ['save', 'resubmit'];

    /** Checklist inputs, which TokenChecklistService saves on the checklist rather than as token fields. */
    public const CHECKLIST_INPUTS = ['documents', 'attested_documents', 'attested_source', 'reused_documents', 'reuse_confirmed', 'exception_reasons', 'remove_documents'];

    /** Checklist inputs that belong to one row and may not be sent for a recommended worker the application does not have. */
    private const ROW_INPUTS = ['documents', 'attested_documents', 'reused_documents', 'reuse_confirmed', 'exception_reasons'];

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
        $supportsRecommendedWorkers = $category?->supportsRecommendedWorkers() ?? false;
        $isUpdate = $this->token() !== null;
        $needsQuantity = $this->portalAction() !== 'draft';

        return [
            'action' => ['nullable', Rule::in($this->isCorrection() ? self::CORRECTION_ACTIONS : self::DRAFT_ACTIONS)],
            'company_id' => [Rule::excludeIf($isUpdate), 'required', Rule::exists('companies', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'token_category_id' => [Rule::excludeIf($this->isCorrection()), 'required', Rule::exists('token_categories', 'id')->where('is_active', true)],
            'demanded_workers' => [Rule::excludeUnless($isDemand), Rule::requiredIf($isDemand && $needsQuantity), 'nullable', 'integer', 'min:1', 'max:10000'],
            'required_visa_attestation' => [Rule::excludeUnless($isVisa), Rule::requiredIf($isVisa && $needsQuantity), 'nullable', 'integer', 'min:1', 'max:10000'],
            'required_worker_changes' => [Rule::excludeUnless($isWorkerChange), Rule::requiredIf($isWorkerChange && $needsQuantity), 'nullable', 'integer', 'min:1', 'max:10000'],
            // The recommended workers decide which per-worker sections were submitted and reviewed, so they stay fixed after submission.
            'recommended_workers' => [Rule::excludeUnless($supportsRecommendedWorkers && ! $this->isCorrection()), Rule::requiredIf($supportsRecommendedWorkers && $needsQuantity), 'nullable', 'integer', 'min:0', 'max:'.Token::MAX_RECOMMENDED_WORKERS],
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
        $attributes = ['portal_notes' => 'note / description', 'recommended_workers' => 'recommended workers'];
        foreach ($this->checklistRows() as ['key' => $key, 'label' => $label]) {
            foreach ([...array_map(fn (string $input): string => $input.'.'.$key, self::ROW_INPUTS), 'documents.'.$key.'.*'] as $field) {
                $attributes[$field] = $label;
            }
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
            'demand_letter.prohibited' => TokenChecklistService::checklistHoldsDemandLetter($this->selectedCategory())
                ? 'Upload the demand letter in its section of the required documents.'
                : 'Upload a new document version from the token page.',
            'recommended_workers.required' => 'Choose how many recommended workers this application has.',
        ];
        foreach ($this->checklistRows() as ['key' => $key, 'label' => $label, 'requirement' => $requirement, 'inForm' => $inForm]) {
            if (! $inForm) {
                foreach (self::ROW_INPUTS as $input) {
                    $messages[$input.'.'.$key.'.prohibited'] = $label.' is not part of this application. Check the number of recommended workers.';
                }

                continue;
            }
            $fileKey = 'documents.'.$key.($requirement->allows_multiple_files ? '.*' : '');
            $messages[$fileKey.'.file'] = $label.': upload PDF files only.';
            $messages[$fileKey.'.mimes'] = $label.': upload PDF files only.';
            $messages[$fileKey.'.extensions'] = $label.': upload PDF files only.';
            $messages[$fileKey.'.max'] = $label.': each file may not be larger than '.$requirement->max_file_size_mb.' MB.';
            $messages[$fileKey.'.uploaded'] = $label.': a file could not be uploaded. It may be larger than '.$requirement->max_file_size_mb.' MB.';
            $messages['attested_documents.'.$key.'.in'] = $label.': choose one of your attested demand letters for this company.';
            $messages['attested_documents.'.$key.'.prohibits'] = $label.': choose an attested demand letter or upload a copy, not both.';
            $messages['reused_documents.'.$key.'.in'] = $label.': choose one of your verified documents for this company.';
            $messages['reused_documents.'.$key.'.prohibits'] = $label.': reuse a verified document or upload a new file, not both.';
            $messages['reuse_confirmed.'.$key.'.accepted'] = 'Confirm that the reused '.$label.' document is still valid, unchanged, and authorized for this company.';
            $messages['exception_reasons.'.$key.'.prohibited'] = $label.': upload the document. It cannot be explained instead.';
            $messages['exception_reasons.'.$key.'.max'] = $label.': the explanation may not be longer than 2000 characters.';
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

    /**
     * How many recommended workers the form is for: the submitted choice on a new application or draft,
     * the token's own number once it is submitted. 0 for Visa Attestation.
     */
    public function recommendedWorkerCount(): int
    {
        if (! ($this->selectedCategory()?->supportsRecommendedWorkers() ?? false)) {
            return 0;
        }
        if ($this->isCorrection()) {
            return $this->token()->recommendedWorkerCount();
        }
        $value = $this->input('recommended_workers');

        return is_numeric($value) ? max(0, min(Token::MAX_RECOMMENDED_WORKERS, (int) $value)) : 0;
    }

    /**
     * Every possible checklist row of the chosen category, and whether its inputs may be sent.
     *
     * @return Collection<int, array{key: string, label: string, requirement: DocumentRequirement, slot: int, inForm: bool}>
     */
    private function checklistRows(): Collection
    {
        $recommended = $this->recommendedWorkerCount();

        return $this->checklistRequirements()->flatMap(fn (DocumentRequirement $requirement): array => array_map(fn (int $slot): array => [
            'key' => TokenChecklistService::rowKey($requirement, $slot),
            'label' => TokenChecklistService::rowLabel($requirement, $slot),
            'requirement' => $requirement,
            'slot' => $slot,
            'inForm' => $slot === 0 || $slot <= $recommended,
        ], TokenChecklistService::slotsFor($requirement)))->values();
    }

    /** @return array<string, mixed> */
    private function checklistRules(): array
    {
        $rules = [];
        foreach ($this->checklistRows() as ['key' => $key, 'requirement' => $requirement, 'inForm' => $inForm]) {
            if (! $inForm) {
                foreach (self::ROW_INPUTS as $input) {
                    $rules[$input.'.'.$key] = ['prohibited'];
                }

                continue;
            }

            $file = File::types(['pdf'])->extensions(['pdf'])->max($requirement->maxFileSizeKilobytes());
            if ($requirement->allows_multiple_files) {
                $rules['documents.'.$key] = ['nullable', 'array'];
                $rules['documents.'.$key.'.*'] = [$file];
            } else {
                $rules['documents.'.$key] = ['nullable', $file];
            }
            if ($requirement->accepts_attested_demand_letter) {
                $rules['attested_documents.'.$key] = ['nullable', 'integer', Rule::in($this->attestedLetterIds()), 'prohibits:documents.'.$key];
            }
            if ($requirement->reusable_for_company) {
                $rules['reused_documents.'.$key] = ['nullable', 'integer', Rule::in($this->reusableDocumentIds($requirement)), 'prohibits:documents.'.$key];
                $rules['reuse_confirmed.'.$key] = [Rule::excludeUnless(filled($this->input('reused_documents.'.$key))), 'accepted'];
            }
            if ($requirement->accepts_attested_demand_letter || $requirement->reusable_for_company) {
                $rules['attested_source.'.$key] = ['nullable', Rule::in(['portal', 'upload'])];
            }
            $rules['exception_reasons.'.$key] = TokenChecklistService::acceptsException($requirement) ? ['nullable', 'string', 'max:2000'] : ['prohibited'];
        }

        return $rules;
    }

    /** The company the token is for: fixed once the token exists, otherwise the one chosen on the form. */
    private function companyId(): ?int
    {
        return $this->token()?->company_id ?? ($this->integer('company_id') ?: null);
    }

    /** @return list<int> Attested demand letters the user may choose for this token's company. */
    private function attestedLetterIds(): array
    {
        return TokenChecklistService::attestedDemandLetters($this->user(), (int) $this->companyId())->pluck('id')->all();
    }

    /** @return list<int> Verified documents of this section the user may reuse for this token's company. */
    private function reusableDocumentIds(DocumentRequirement $requirement): array
    {
        return TokenChecklistService::reusableDocuments($this->user(), $requirement, $this->companyId(), $this->token())->pluck('id')->all();
    }

    /**
     * The optional demand letter is part of a new application, and of a draft that does not have one yet,
     * unless the category's checklist has its own section for the demand letter.
     */
    private function acceptsDemandLetter(): bool
    {
        if (TokenChecklistService::checklistHoldsDemandLetter($this->selectedCategory())) {
            return false;
        }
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
