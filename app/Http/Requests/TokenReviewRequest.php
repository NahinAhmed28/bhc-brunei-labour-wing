<?php

namespace App\Http\Requests;

use App\DocumentReviewStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The review panel: each document's check, the originals and payment checks, and the decision. */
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
            'items.*.status' => ['required', Rule::enum(DocumentReviewStatus::class)],
            'items.*.remark' => ['nullable', 'string', 'max:2000'],
            'items.*.original_status' => ['nullable', Rule::enum(DocumentReviewStatus::class)],
            'items.*.original_remark' => ['nullable', 'string', 'max:2000'],
            'payment_status' => ['required', Rule::enum(DocumentReviewStatus::class)],
            'payment_remark' => ['nullable', 'string', 'max:2000'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'receipt_number' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'items.*.status' => 'document check',
            'items.*.remark' => 'remark',
            'items.*.original_status' => 'original check',
            'items.*.original_remark' => 'original remark',
            'payment_status' => 'payment check',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'decision_note.required' => $this->input('decision') === 'reject'
                ? 'Write why the application is rejected. The agency or company will see it.'
                : 'Write the feedback the agency or company will see when the token is returned.',
        ];
    }
}
