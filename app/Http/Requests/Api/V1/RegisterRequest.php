<?php

namespace App\Http\Requests\Api\V1;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A customer signing up in the agency's app. The username is picked for them.
 */
class RegisterRequest extends FormRequest
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Anyone may sign up; the agency is the one whose domain was called.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'first_name' => $this->givenNameRules(),
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => $this->givenNameRules(),
            'contact_number' => ['nullable', 'string', 'max:20'],
            'email' => $this->emailRules(),
            'password' => $this->passwordRules(),
            'device_name' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * Get the custom messages for the rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => __('This email already has an account. Sign in instead.'),
        ];
    }
}
