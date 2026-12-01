<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * An agency portal login. The linked agency is chosen once, when the login is created, because it
 * decides which tokens and documents the login can see.
 */
class PortalUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('email')) {
            $this->merge(['email' => Str::lower(trim((string) $this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $portalUser = $this->portalUser();
        $isUpdate = $portalUser !== null;

        return [
            'agency_id' => $isUpdate ? ['prohibited'] : ['required', Rule::exists('agencies', 'id')->whereNull('deleted_at'), Rule::unique('users', 'agency_id')],
            'company_id' => ['prohibited'],
            'role_id' => ['prohibited'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($portalUser)],
            'password' => [$isUpdate ? 'nullable' : 'required', 'string', 'min:8', 'confirmed'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /** Emails are compared without case, as the login form does. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $email = $this->input('email');
            if ($validator->errors()->has('email') || ! is_string($email)) {
                return;
            }
            $taken = User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])
                ->when($this->portalUser(), fn ($users, User $portalUser) => $users->whereKeyNot($portalUser->id))
                ->exists();
            if ($taken) {
                $validator->errors()->add('email', 'This email address is already used by another user.');
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['agency_id' => 'agency'];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'agency_id.unique' => 'This agency already has a portal login.',
            'agency_id.prohibited' => 'The linked agency cannot change. Delete this login and create a new one instead.',
            'company_id.prohibited' => 'Portal logins can only be linked to an agency.',
            'email.unique' => 'This email address is already used by another user.',
        ];
    }

    private function portalUser(): ?User
    {
        $portalUser = $this->route('user');

        return $portalUser instanceof User ? $portalUser : null;
    }
}
