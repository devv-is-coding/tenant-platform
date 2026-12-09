<?php

namespace App\Http\Requests\Api\V1;

use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The customer editing their own details. Only what is sent changes. The
 * email is changed in the app through Firebase, which confirms the new
 * address first; it follows here at the next sign-in or GET /me.
 */
class UpdateMeRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * The `customer` middleware has already decided who may.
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
            'first_name' => ['sometimes', ...$this->givenNameRules()],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'last_name' => ['sometimes', ...$this->givenNameRules()],
            'contact_number' => ['sometimes', 'nullable', 'string', 'max:20'],
        ];
    }
}
