<?php

namespace App\Http\Requests\Profile;

use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The signed-in user's own name and phone. Email changes are not supported yet (they need re-verification). */
class UpdateProfileRequest extends FormRequest
{
    use NormalizesPhone;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->name)) {
            $this->merge(['name' => trim($this->name)]);
        }
        $this->normalizePhone();
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'phone' => ['sometimes', 'required', 'string', 'regex:'.self::PHONE_REGEX,
                Rule::unique('users', 'phone')->ignore($this->user()->id)],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.unique' => 'An account with this phone number already exists.',
            'phone.regex' => 'Enter a valid phone number (7 to 15 digits, optionally starting with +).',
        ];
    }
}
