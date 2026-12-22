<?php

namespace App\Http\Requests\User;

use App\Enums\UserStatus;
use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    use NormalizesPhone;

    public function authorize(): bool
    {
        return true; // UserPolicy checks permission and hierarchy in the controller.
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePhone();
    }

    public function rules(): array
    {
        $userId = $this->route('user')?->id;

        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:'.self::PHONE_REGEX,
                Rule::unique('users', 'phone')->ignore($userId)],
            'status' => ['sometimes', 'required', Rule::enum(UserStatus::class)],
        ];
    }
}
