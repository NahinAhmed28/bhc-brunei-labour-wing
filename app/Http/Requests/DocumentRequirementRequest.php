<?php

namespace App\Http\Requests;

use App\Models\DocumentRequirement;
use App\Models\TokenCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** One document on a token category's checklist, as an administrator configures it, with its checkpoints. */
class DocumentRequirementRequest extends FormRequest
{
    /** The longest checklist reference a checkpoint may have, matching document_checkpoints.checklist_reference. */
    public const CHECKPOINT_REFERENCE_MAX = 20;

    public const CHECKPOINT_LABEL_MAX = 255;

    /** The boolean switches of the form, sent as 0 or 1. */
    private const FLAGS = [
        'is_required', 'allows_multiple_files', 'accepts_attested_demand_letter', 'requires_original_verification', 'is_sensitive',
        'per_recommended_worker', 'allows_exception', 'reusable_for_company', 'provides_demand_letter', 'is_active',
    ];

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $category = $this->category();
        $hasWorkerQuantity = $category?->workerQuantityField() !== null;

        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'checklist_reference' => ['nullable', 'string', 'max:50'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'is_required' => ['nullable', 'boolean'],
            'allows_multiple_files' => ['nullable', 'boolean'],
            'max_file_size_mb' => ['required', 'integer', 'min:1', 'max:'.DocumentRequirement::MAX_FILE_SIZE_LIMIT_MB],
            'required_above_workers' => [Rule::prohibitedIf(! $hasWorkerQuantity), 'nullable', 'integer', 'min:0', 'max:10000'],
            'accepts_attested_demand_letter' => ['nullable', 'boolean'],
            'requires_original_verification' => ['nullable', 'boolean'],
            'is_sensitive' => ['nullable', 'boolean'],
            'per_recommended_worker' => ['nullable', 'boolean'],
            'allows_exception' => ['nullable', 'boolean'],
            'reusable_for_company' => ['nullable', 'boolean'],
            'provides_demand_letter' => ['nullable', 'boolean'],
            'checkpoints' => ['nullable', 'string', 'max:20000'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'max_file_size_mb' => 'maximum file size',
            'required_above_workers' => 'worker threshold',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required_above_workers.prohibited' => 'This category has no number of workers, so a worker threshold cannot apply to it.',
        ];
    }

    /**
     * The rules that combine several switches, the category's other documents, and the checkpoint lines.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->boolean('accepts_attested_demand_letter') && $this->boolean('reusable_for_company')) {
                $validator->errors()->add('reusable_for_company', 'A document cannot both accept an attested demand letter and reuse a verified company document. Choose one.');
            }

            $category = $this->category();
            $current = $this->route('document_requirement');
            $current = $current instanceof DocumentRequirement ? $current : null;
            if ($this->boolean('per_recommended_worker') && ! ($category?->isDemandLetterSubmission() ?? false)) {
                $validator->errors()->add('per_recommended_worker', 'Only the Demand Letter Submission category has recommended workers.');
            }
            if ($current !== null && $this->boolean('per_recommended_worker') !== $current->per_recommended_worker && $current->checklistItems()->exists()) {
                $validator->errors()->add('per_recommended_worker', 'Create a new section instead: tokens already use this section.');
            }

            if ($this->boolean('provides_demand_letter')) {
                if (! $this->boolean('is_required')) {
                    $validator->errors()->add('is_required', 'The document that holds the demand letter is mandatory. Keep it required.');
                }
                if ($this->boolean('allows_exception')) {
                    $validator->errors()->add('allows_exception', 'The demand letter is mandatory, so the agency cannot explain it instead of uploading it. Turn off the explanation.');
                }
            }

            if ($this->boolean('provides_demand_letter') && $this->boolean('is_active') && $category !== null) {
                $other = $category->documentRequirements()->where('is_active', true)->where('provides_demand_letter', true)
                    ->when($current !== null, fn ($query) => $query->whereKeyNot($current->id))
                    ->first();
                if ($other !== null) {
                    $validator->errors()->add('provides_demand_letter', 'The '.$other->name.' document already holds the demand letter for this category. Only one active document can.');
                }
            }

            foreach ($this->checkpointLineErrors() as $message) {
                $validator->errors()->add('checkpoints', $message);
            }
        }];
    }

    /** @return array<string, mixed> The validated values with every switch as a boolean, without the checkpoints. */
    public function requirementData(): array
    {
        $flags = [];
        foreach (self::FLAGS as $flag) {
            $flags[$flag] = $this->boolean($flag);
        }

        return array_merge($this->safe()->except([...self::FLAGS, 'checkpoints']), $flags, [
            'display_order' => (int) ($this->validated('display_order') ?? 0),
        ]);
    }

    /**
     * The checkpoints typed one per line, in order, as "label" or "REF | label". Blank lines are skipped.
     *
     * @return list<array{checklist_reference: ?string, label: string}>
     */
    public function checkpointLines(): array
    {
        $lines = [];
        foreach (preg_split('/\R/', (string) $this->input('checkpoints')) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$reference, $label] = str_contains($line, '|') ? explode('|', $line, 2) : [null, $line];
            $reference = $reference === null ? null : (trim($reference) ?: null);
            $lines[] = ['checklist_reference' => $reference, 'label' => trim($label)];
        }

        return $lines;
    }

    /** @return list<string> */
    private function checkpointLineErrors(): array
    {
        $errors = [];
        $labels = [];
        foreach ($this->checkpointLines() as $index => ['checklist_reference' => $reference, 'label' => $label]) {
            $line = 'Checkpoint line '.($index + 1);
            if ($label === '') {
                $errors[] = $line.' needs a label after the |.';
            } elseif (mb_strlen($label) > self::CHECKPOINT_LABEL_MAX) {
                $errors[] = $line.': the label can have at most '.self::CHECKPOINT_LABEL_MAX.' characters.';
            } elseif (in_array(mb_strtolower($label), $labels, true)) {
                $errors[] = $line.' repeats the label "'.$label.'". Each checkpoint needs a different label.';
            }
            if ($reference !== null && mb_strlen($reference) > self::CHECKPOINT_REFERENCE_MAX) {
                $errors[] = $line.': the checklist reference can have at most '.self::CHECKPOINT_REFERENCE_MAX.' characters.';
            }
            $labels[] = mb_strtolower($label);
        }

        return $errors;
    }

    private function category(): ?TokenCategory
    {
        $category = $this->route('token_category');

        return $category instanceof TokenCategory ? $category : null;
    }
}
