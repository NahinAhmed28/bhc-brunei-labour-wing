<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PortalPasswordRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->canAccessPortal() ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'email' => ['prohibited'],
            'name' => ['prohibited'],
            'role_id' => ['prohibited'],
            'agency_id' => ['prohibited'],
            'company_id' => ['prohibited'],
            'is_active' => ['prohibited'],
        ];
    }
}
