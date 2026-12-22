<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class AssignRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route middleware checks roles.assign; UserService checks the hierarchy.
    }

    public function rules(): array
    {
        return [
            'roles' => ['required', 'array', 'min:1', 'max:5'],
            'roles.*' => ['required', 'string', 'distinct', 'exists:roles,slug'],
        ];
    }
}
