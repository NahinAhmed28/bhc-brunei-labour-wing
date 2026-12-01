<?php

namespace App\Http\Requests;

use App\Models\DocumentRequirement;
use App\Models\TokenCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One document on a token category's checklist, as an administrator configures it. */
class DocumentRequirementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $category = $this->route('token_category');
        $hasWorkerQuantity = $category instanceof TokenCategory && $category->workerQuantityField() !== null;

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

    /** @return array<string, mixed> The validated values with every checkbox as a boolean. */
    public function requirementData(): array
    {
        return array_merge($this->safe()->except(['is_required', 'allows_multiple_files', 'accepts_attested_demand_letter', 'requires_original_verification', 'is_sensitive', 'is_active']), [
            'is_required' => $this->boolean('is_required'),
            'allows_multiple_files' => $this->boolean('allows_multiple_files'),
            'accepts_attested_demand_letter' => $this->boolean('accepts_attested_demand_letter'),
            'requires_original_verification' => $this->boolean('requires_original_verification'),
            'is_sensitive' => $this->boolean('is_sensitive'),
            'is_active' => $this->boolean('is_active'),
            'display_order' => (int) ($this->validated('display_order') ?? 0),
        ]);
    }
}
