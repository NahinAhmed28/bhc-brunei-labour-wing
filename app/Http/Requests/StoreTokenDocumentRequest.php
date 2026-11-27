<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

class StoreTokenDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('uploadDocuments', $this->route('token')) ?? false;
    }

    public function rules(): array
    {
        $isPortalUser = $this->user()->isPortalUser();
        $types = $isPortalUser && $this->input('type') === 'demand-letter' ? ['pdf'] : ['pdf', 'jpg', 'jpeg', 'png'];

        return [
            'type' => ['required', 'in:confirmation-letter,demand-letter'],
            'file' => [
                'required',
                File::types($types)
                    ->extensions($types)
                    ->max(10 * 1024),
            ],
            'portal_notes' => [Rule::excludeIf(! $isPortalUser), 'nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['portal_notes' => 'note / description'];
    }
}
