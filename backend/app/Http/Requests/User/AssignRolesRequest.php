<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class AssignRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // UserPolicy::assignRoles checks permission and hierarchy in the controller.
    }

    public function rules(): array
    {
        return [
            'roles' => ['required', 'array', 'min:1', 'max:5'],
            'roles.*' => ['required', 'string', 'distinct', 'exists:roles,slug'],
        ];
    }
}
