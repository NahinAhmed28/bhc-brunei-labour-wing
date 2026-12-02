<?php

namespace App\Http\Requests;

use App\DocumentReviewStatus;
use App\Models\Token;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The review panel: each document's check (or, for a section with checkpoints, each checkpoint's check),
 * the originals and payment checks, and the decision. Items are keyed by checklist row key.
 */
class TokenReviewRequest extends FormRequest
{
    public const DECISIONS = ['save', 'approve', 'return', 'reject'];

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(self::DECISIONS)],
            'decision_note' => [Rule::requiredIf(in_array($this->input('decision'), ['return', 'reject'], true)), 'nullable', 'string', 'max:5000'],
            'items' => ['nullable', 'array'],
            'items.*.remark' => ['nullable', 'string', 'max:2000'],
            'items.*.original_status' => ['nullable', Rule::enum(DocumentReviewStatus::class)],
            'items.*.original_remark' => ['nullable', 'string', 'max:2000'],
            'items.*.checks' => ['nullable', 'array'],
            'items.*.checks.*.status' => ['nullable', Rule::enum(DocumentReviewStatus::class)],
            'items.*.checks.*.remark' => ['nullable', 'string', 'max:2000'],
            'payment_status' => ['required', Rule::enum(DocumentReviewStatus::class)],
            'payment_remark' => ['nullable', 'string', 'max:2000'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'receipt_number' => ['nullable', 'string', 'max:255'],
        ] + $this->itemStatusRules();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'items.*.status' => 'document check',
            'items.*.remark' => 'remark',
            'items.*.original_status' => 'original check',
            'items.*.original_remark' => 'original remark',
            'items.*.checks.*.status' => 'checkpoint check',
            'items.*.checks.*.remark' => 'checkpoint remark',
            'payment_status' => 'payment check',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'decision_note.required' => $this->input('decision') === 'reject'
                ? 'Write why the application is rejected. The agency will see it.'
                : 'Write the feedback the agency will see when the token is returned.',
        ];
    }

    /**
     * The section check of each submitted row: required for a section reviewed as a whole, optional for a
     * section with checkpoints, whose status follows from its checkpoints.
     *
     * @return array<string, list<mixed>>
     */
    private function itemStatusRules(): array
    {
        $items = $this->input('items');
        if (! is_array($items) || $items === []) {
            return [];
        }

        $token = $this->route('token');
        $checkpointRequirementIds = $token instanceof Token
            ? ($token->category?->documentRequirements()->whereHas('checkpoints')->pluck('id')->all() ?? [])
            : [];

        $rules = [];
        foreach (array_keys($items) as $key) {
            $requirementId = (int) strtok((string) $key, '-');
            $rules['items.'.$key.'.status'] = [in_array($requirementId, $checkpointRequirementIds, true) ? 'nullable' : 'required', Rule::enum(DocumentReviewStatus::class)];
        }

        return $rules;
    }
}
