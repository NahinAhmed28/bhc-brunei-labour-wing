<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PortalAccountPasswordRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'email' => ['prohibited'],
            'name' => ['prohibited'],
            'role_id' => ['prohibited'],
            'agency_id' => ['prohibited'],
            'company_id' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['email.prohibited' => 'The portal login email is locked and cannot be changed.'];
    }
}
